<?php
/**
 * GroupsExporter — exports xf_user_group into user_groups.jsonl.
 *
 * Small table (9 rows), but goes through the same chunked engine for consistency.
 * Lossless: we keep the name and presentation attributes; mapping to Flarum groups
 * is done at import time.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class GroupsExporter extends AbstractExporter
{
    public function taskName(): string
    {
        return 'groups';
    }

    public function outputFilename(): string
    {
        return 'user_groups.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('user_group');
    }

    protected function baseSelect(): string
    {
        return 'SELECT * FROM ' . $this->db->quoteIdent($this->db->table('user_group'));
    }

    protected function keyExpression(): string
    {
        return 'user_group_id';
    }

    protected function keyColumn(): string
    {
        return 'user_group_id';
    }

    public function transform(array $row): ?array
    {
        return [
            'user_group_id' => (int) $row['user_group_id'],
            'title' => (string) ($row['title'] ?? ''),
            'display_style_priority' => isset($row['display_style_priority']) ? (int) $row['display_style_priority'] : 0,
            'username_css' => $row['username_css'] ?? null,
            'user_title' => $row['user_title'] ?? null,
        ];
    }
}
