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
 *                 was under.
 *
 * The ID is preserved: tag.id = node_id.
 * Types: Category/Forum -> tag; Page (and everything else) -> skip + audit.
 * is_restricted/is_hidden is taken from node_access/display_in_list; finer
 * per-group permissions are configured in a later phase.
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\Support\Slug;

final class TagsImporter extends AbstractImporter
{
    private const XF_GUEST_GROUP = 1;
    private const ADMINS = 1;
    private const GUESTS = 2;
    private const MEMBERS = 3;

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

        // Load the whole tree into memory (forums are few).
        foreach ($reader->each() as [$line, $row]) {
            $this->nodes[(int) $row['node_id']] = $row;
        }

        $restricted = $this->loadRestricted();

        $total = count($this->nodes);
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', 0, 0);

        $this->freeTagIds();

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
                'is_restricted' => isset($restricted[$nodeId]) ? 1 : 0,
                'is_hidden' => (int) (empty($node['display_in_list']) ? 1 : 0),
                'discussion_count' => 0,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $this->state->mapId('tag', $nodeId, $nodeId);
            $created++;
            $processed++;
        }

        $this->db->transaction(function () use ($rows, $restricted) {
            foreach (array_chunk($rows, 200) as $chunk) {
                $this->db->table('tags')->insert($chunk);
            }
            $this->grantAccess($restricted);
        });

        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $created tags created, $skipped skipped (of $total nodes).");
    }

    /**
     * Tags keep the XenForo node id, so a tag that already uses one of those ids
     * (Flarum's default "General" is id 1) moves to a free id.
     */
    private function freeTagIds(): void
    {
        $existing = array_map('intval', $this->db->table('tags')->pluck('id')->all());
        $next = max(array_merge([0], $existing, array_keys($this->nodes)));
        foreach (array_intersect($existing, array_keys($this->nodes)) as $id) {
            $new = ++$next;
            $this->db->transaction(function () use ($id, $new): void {
                $tag = (array) $this->db->table('tags')->where('id', $id)->first();
                // The slug is unique: release it before inserting the copy
                $this->db->table('tags')->where('id', $id)->update(['slug' => $tag['slug'] . '-moving']);
                $this->db->table('tags')->insert(['id' => $new] + $tag);
                $this->db->table('tags')->where('parent_id', $id)->update(['parent_id' => $new]);
                foreach (['discussion_tag', 'tag_user'] as $table) {
                    $this->db->table($table)->where('tag_id', $id)->update(['tag_id' => $new]);
                }
                foreach ($this->db->table('group_permission')->where('permission', 'like', "tag{$id}.%")->get() as $p) {
                    $this->db->table('group_permission')->where('group_id', $p->group_id)->where('permission', $p->permission)
                        ->update(['permission' => "tag{$new}." . substr($p->permission, strlen("tag{$id}."))]);
                }
                $this->db->table('tags')->where('id', $id)->delete();
            });
            if ($id === 1) {
                $this->state->setSetting('fallback_tag_id', (string) $new);
            }
            $this->log("Existing tag $id moved to id $new.");
        }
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
     * Forums that not everyone may see: node_id => row of node_access.jsonl.
     * Forums hidden only from guests count too, otherwise they would become public.
     *
     * @return array<int,array<string,mixed>>
     */
    private function loadRestricted(): array
    {
        $out = [];
        $reader = $this->reader('node_access.jsonl');
        if (!$reader->exists()) {
            return $out;
        }
        foreach ($reader->each() as [$line, $row]) {
            $groups = $row['view_allowed_groups'] ?? null;
            $guestsSee = $groups === null || in_array(self::XF_GUEST_GROUP, array_map('intval', $groups), true);
            if (!empty($row['is_restricted']) || !$guestsSee) {
                $out[(int) $row['node_id']] = $row;
            }
        }
        return $out;
    }

    /**
     * Let the groups that saw a restricted forum in XF see its tag, with the same
     * rights they have in the rest of the Flarum forum. Everything uncertain stays
     * visible to administrators only.
     *
     * @param array<int,array<string,mixed>> $restricted
     */
    private function grantAccess(array $restricted): void
    {
        $rights = [];
        foreach ($this->db->table('group_permission')->get() as $p) {
            if (in_array($p->permission, ['viewForum', 'startDiscussion'], true) || strpos($p->permission, 'discussion.') === 0) {
                $rights[(int) $p->group_id][] = (string) $p->permission;
            }
        }
        $groupMap = $this->state->getMap('group');

        foreach ($restricted as $nodeId => $row) {
            if (!isset($this->nodes[$nodeId])) {
                continue;
            }
            $prefix = "tag{$nodeId}.";
            // Left over from an earlier import
            $this->db->table('group_permission')->where('permission', 'like', $prefix . '%')->delete();

            $title = (string) ($this->nodes[$nodeId]['title'] ?? $nodeId);
            if (!empty($row['user_deny'])) {
                $this->log("Forum \"$title\": some members were blocked individually, which Flarum cannot do. Only admins see it; set its permissions by hand.");
                $this->state->addAudit('tags', 'restricted_admins_only', 'forum with individually blocked members -> visible to admins only', 1);
                continue;
            }
            $insert = [];
            foreach ($row['view_allowed_groups'] ?? [] as $xfGroup) {
                $group = $groupMap[(int) $xfGroup] ?? null;
                if ($group === null || $group === self::ADMINS) {
                    continue;
                }
                $has = array_merge(['viewForum'], $rights[$group] ?? [], $group === self::GUESTS ? [] : ($rights[self::MEMBERS] ?? []));
                foreach (array_unique($has) as $permission) {
                    $insert[] = ['group_id' => $group, 'permission' => $prefix . $permission];
                }
            }
            if ($insert !== []) {
                $this->db->table('group_permission')->insertOrIgnore($insert);
            }
            $groups = count(array_unique(array_column($insert, 'group_id')));
            $extra = count($row['user_allow'] ?? []);
            $this->log("Forum \"$title\": restricted, visible to admins and $groups groups"
                . ($extra > 0 ? "; $extra members with individual access must be added by hand." : '.'));
            $this->state->addAudit('tags', 'restricted', 'forum not visible to everyone -> restricted tag with the same groups', 1);
            if ($extra > 0) {
                $this->state->addAudit('tags', 'individual_access_lost', 'access given to individual members has no equivalent -> add by hand', $extra);
            }
        }
    }
}
