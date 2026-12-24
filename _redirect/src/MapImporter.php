<?php

declare(strict_types=1);

namespace Tallyst\XfRedirect;

use Illuminate\Database\ConnectionInterface;

/**
 * Loads redirects.jsonl (written by the migrator) into xf_migration_map,
 * replacing the previous map. Used by the migrator's `links` command and by
 * `php flarum redirect:import-map`.
 */
final class MapImporter
{
    public function __construct(private ConnectionInterface $db)
    {
    }

    /** @return int number of imported records */
    public function import(string $file): int
    {
        $fp = is_file($file) ? fopen($file, 'rb') : false;
        if ($fp === false) {
            throw new \RuntimeException("Cannot read: $file");
        }

        try {
            return $this->db->transaction(function () use ($fp): int {
                // delete, not truncate: truncate would commit the transaction
                $this->db->table('xf_migration_map')->delete();
                $rows = [];
                $n = 0;
                while (($line = fgets($fp)) !== false) {
                    $rec = json_decode(trim($line), true);
                    $row = is_array($rec) ? $this->toRow($rec) : null;
                    if ($row === null) {
                        continue;
                    }
                    $rows[] = $row;
                    $n++;
                    if (count($rows) >= 500) {
                        $this->db->table('xf_migration_map')->insert($rows);
                        $rows = [];
                    }
                }
                if ($rows !== []) {
                    $this->db->table('xf_migration_map')->insert($rows);
                }
                return $n;
            });
        } finally {
            fclose($fp);
        }
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>|null
     */
    private function toRow(array $r): ?array
    {
        $row = match ($r['type'] ?? '') {
            'meta' => [null, (string) ($r['new_base_url'] ?? ''), ['xf_per_page' => (int) ($r['xf_per_page'] ?? 20)]],
            'domain' => [null, strtolower((string) ($r['host'] ?? '')), null],
            'path' => [null, (string) ($r['path'] ?? ''), null],
            'node' => [(int) ($r['node_id'] ?? 0), isset($r['node_name']) ? (string) $r['node_name'] : null, null],
            'user_x' => [(int) ($r['xf_id'] ?? 0), (string) ($r['flarum_id'] ?? ''), null],
            'attachment' => [(int) ($r['id'] ?? 0), (string) ($r['path'] ?? ''), ['post_id' => (int) ($r['post_id'] ?? 0)]],
            default => null,
        };
        if ($row === null || mb_strlen((string) $row[1]) > 255) {
            return null;
        }
        return [
            'source_type' => (string) $r['type'],
            'source_id' => $row[0],
            'target' => $row[1],
            'extra' => $row[2] !== null ? json_encode($row[2]) : null,
        ];
    }
}
