<?php
/**
 * TagsImporter — nodes.jsonl -> Flarum tags (+ idmap 'tag').
 *
 * FLATTEN 3 -> 2 levels (Flarum tags support only 2 levels: primary and
 * their children; a child cannot have a child):
 *   - depth 0  -> PRIMARY tag (parent_id = NULL, is_primary = 1)
 *   - depth 1  -> child of its depth-0 parent
 *   - depth 2  -> child of its depth-0 ANCESTOR (grandparent); i.e. a node from level 3
 *                 is moved to level 2, but under the same top node its parent
 *                 was under. (User's decision.)
 *
 * The ID is preserved: tag.id = node_id (range 95..273, no collision with seed tag id=1).
 * Types: Category/Forum -> tag; Page (and everything else) -> skip + audit.
 * is_restricted/is_hidden is taken from node_access/display_in_list; finer
 * per-group permissions are configured in a later phase.
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\Support\Slug;

final class TagsImporter extends AbstractImporter
{
    /** @var array<int,array<string,mixed>> node_id => node */
    private array $nodes = [];

    public function name(): string
    {
        return 'tags';
    }

    public function run(): void
    {
        $reader = $this->reader('nodes.jsonl');
        if (!$reader->exists()) {
            $this->log('nodes.jsonl does not exist — skipping.');
            return;
        }

        // Load the whole tree into memory (small: 146 nodes).
        foreach ($reader->each() as [$line, $row]) {
            $this->nodes[(int) $row['node_id']] = $row;
        }

        // node_id => is_restricted (from node_access).
        $restricted = $this->loadRestricted();

        $total = count($this->nodes);
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', 0, 0);

        // Existing slugs (seed 'general' etc.) for uniqueness.
        $usedSlugs = [];
        foreach ($this->db->table('tags')->pluck('slug') as $slug) {
            $usedSlugs[(string) $slug] = true;
        }

        $processed = 0;
        $created = 0;
        $skipped = 0;
        $rows = [];

        // Sort by depth then display_order (parent comes before children; although the FK
        // is not required because we preserve the ids, this gives a tidy position order).
        $sorted = $this->nodes;
        uasort($sorted, static function ($a, $b) {
            return [$a['depth'], $a['display_order']] <=> [$b['depth'], $b['display_order']];
        });

        foreach ($sorted as $nodeId => $node) {
            $type = (string) ($node['node_type_id'] ?? '');
            if ($type !== 'Category' && $type !== 'Forum') {
                $this->state->addAudit('tags', 'skip_' . strtolower($type ?: 'unknown'),
                    "node type '$type' has no Flarum equivalent -> skipped", 1);
                $skipped++;
                $processed++;
                continue;
            }

            $depth = (int) ($node['depth'] ?? 0);
            $parentId = null;
            $isPrimary = 0;
            if ($depth === 0) {
                $isPrimary = 1;
            } else {
                $parentId = $this->topAncestorId($nodeId);
                if ($parentId === $nodeId || $parentId === null) {
                    // Safety net: if the chain breaks, treat as primary.
                    $parentId = null;
                    $isPrimary = 1;
                } elseif ($depth >= 2) {
                    $this->state->addAudit('tags', 'flattened_l3_to_l2',
                        'level 3 moved to level 2 (under depth-0 ancestor)', 1);
                }
            }

            $title = trim((string) ($node['title'] ?? ('Tag ' . $nodeId)));
            $nodeName = $node['node_name'] ?? null;
            $slugBase = ($nodeName !== null && $nodeName !== '') ? Slug::make((string) $nodeName) : Slug::make($title);
            $slug = Slug::unique($slugBase, $usedSlugs, $nodeId);

            $rows[] = [
                'id' => $nodeId,
                'name' => mb_substr($title, 0, 100),
                'slug' => $slug,
                'description' => (string) ($node['description'] ?? '') ?: null,
                'color' => $this->randomColor(),
                'is_primary' => $isPrimary,
                'position' => (int) ($node['display_order'] ?? 0),
                'parent_id' => $parentId,
                'default_sort' => null,
                'is_restricted' => !empty($restricted[$nodeId]) ? 1 : 0,
                'is_hidden' => (int) (empty($node['display_in_list']) ? 1 : 0),
                'discussion_count' => 0,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $this->state->mapId('tag', $nodeId, $nodeId);
            $created++;
            $processed++;
        }

        $this->db->transaction(function () use ($rows) {
            foreach (array_chunk($rows, 200) as $chunk) {
                $this->db->table('tags')->insert($chunk);
            }
        });

        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $created tags created, $skipped skipped (of $total nodes).");
    }

    /**
     * Random pleasant color (#RRGGBB) for a tag's visual identity.
     * Uses HSL with fixed saturation/lightness to avoid overly dark/pale tones.
     */
    private function randomColor(): string
    {
        $h = mt_rand(0, 359) / 360.0; // hue
        $s = 0.62;                    // saturation
        $l = 0.55;                    // lightness
        [$r, $g, $b] = $this->hslToRgb($h, $s, $l);
        return sprintf('#%02X%02X%02X', $r, $g, $b);
    }

    /**
     * @return array{0:int,1:int,2:int}
     */
    private function hslToRgb(float $h, float $s, float $l): array
    {
        if ($s == 0.0) {
            $v = (int) round($l * 255);
            return [$v, $v, $v];
        }
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;
        $r = $this->hue2rgb($p, $q, $h + 1 / 3);
        $g = $this->hue2rgb($p, $q, $h);
        $b = $this->hue2rgb($p, $q, $h - 1 / 3);
        return [(int) round($r * 255), (int) round($g * 255), (int) round($b * 255)];
    }

    private function hue2rgb(float $p, float $q, float $t): float
    {
        if ($t < 0) {
            $t += 1;
        }
        if ($t > 1) {
            $t -= 1;
        }
        if ($t < 1 / 6) {
            return $p + ($q - $p) * 6 * $t;
        }
        if ($t < 1 / 2) {
            return $q;
        }
        if ($t < 2 / 3) {
            return $p + ($q - $p) * (2 / 3 - $t) * 6;
        }
        return $p;
    }

    /**
     * Return the node_id of the depth-0 ancestor (top of the tree) for the given node.
     */
    private function topAncestorId(int $nodeId): ?int
    {
        $cur = $nodeId;
        $guard = 0;
        while ($guard++ < 1000) {
            $node = $this->nodes[$cur] ?? null;
            if ($node === null) {
                return null;
            }
            if ((int) ($node['depth'] ?? 0) === 0) {
                return $cur;
            }
            $parent = (int) ($node['parent_node_id'] ?? 0);
            if ($parent <= 0 || !isset($this->nodes[$parent])) {
                // No registered parent — it is the top itself.
                return $cur;
            }
            $cur = $parent;
        }
        return $cur;
    }

    /**
     * @return array<int,bool> node_id => is_restricted
     */
    private function loadRestricted(): array
    {
        $out = [];
        $reader = $this->reader('node_access.jsonl');
        if (!$reader->exists()) {
            return $out;
        }
        foreach ($reader->each() as [$line, $row]) {
            $out[(int) $row['node_id']] = !empty($row['is_restricted']);
        }
        return $out;
    }
}
