<?php
/**
 * GroupsImporter — user_groups.jsonl -> Flarum groups (+ idmap 'group').
 *
 * Mapping of XF -> Flarum reserved groups:
 *   XF 1 (Unregistered/Unconfirmed) -> Flarum 2 (Guest)   [no membership]
 *   XF 2 (Members)                  -> Flarum 3 (Member)   [implicit membership]
 *   XF 3 (Administrative)           -> Flarum 1 (Admin)
 *   XF 4 (Moderator)                -> Flarum 4 (Mod)
 * Other XF groups (Super Moderators, Banned, Listings, Commercial, Premium)
 * are created as NEW Flarum groups (auto id > 4), with reconciliation by name.
 *
 * Note: XF group 52 'Banned' is treated as a suspension at the user level
 * (UsersImporter), so it is NOT assigned membership, but we create the group
 * anyway for record-keeping/mapping.
 */

declare(strict_types=1);

namespace XFIM\Import;

final class GroupsImporter extends AbstractImporter
{
    /** XF user_group_id => Flarum reserved group id. */
    private const RESERVED = [
        1 => 2, // guest
        2 => 3, // member
        3 => 1, // admin
        4 => 4, // mod
    ];

    public function name(): string
    {
        return 'groups';
    }

    public function run(): void
    {
        $reader = $this->reader('user_groups.jsonl');
        if (!$reader->exists()) {
            $this->log('user_groups.jsonl does not exist — skipping.');
            return;
        }

        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', 0, 0);

        // Existing Flarum groups (by name) for reconciliation.
        $existingByName = [];
        foreach ($this->db->table('groups')->get(['id', 'name_singular']) as $g) {
            $existingByName[mb_strtolower((string) $g->name_singular)] = (int) $g->id;
        }
        $maxPosition = (int) ($this->db->table('groups')->max('position') ?? 0);

        $processed = 0;
        $created = 0;
        foreach ($this->iterate($reader, 0, $total) as [$line, $row]) {
            $xfId = (int) $row['user_group_id'];
            $title = trim((string) ($row['title'] ?? ('Group ' . $xfId)));

            if (isset(self::RESERVED[$xfId])) {
                $this->state->mapId('group', $xfId, self::RESERVED[$xfId]);
                $processed++;
                continue;
            }

            $nameKey = mb_strtolower($title);
            if (isset($existingByName[$nameKey])) {
                $this->state->mapId('group', $xfId, $existingByName[$nameKey]);
                $processed++;
                continue;
            }

            $color = $this->extractColor((string) ($row['username_css'] ?? ''));
            $maxPosition++;
            $newId = (int) $this->db->table('groups')->insertGetId([
                'name_singular' => mb_substr($title, 0, 100),
                'name_plural' => mb_substr($title, 0, 100),
                'color' => $color,
                'icon' => null,
                'is_hidden' => 0,
                'position' => $maxPosition,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $existingByName[$nameKey] = $newId;
            $this->state->mapId('group', $xfId, $newId);
            $created++;
            $processed++;
        }

        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $processed groups mapped, $created new created.");
    }

    private function extractColor(string $css): ?string
    {
        if ($css === '') {
            return null;
        }
        if (preg_match('/color\s*:\s*(#[0-9a-fA-F]{3,6})/', $css, $m)) {
            return $m[1];
        }
        return null;
    }
}
