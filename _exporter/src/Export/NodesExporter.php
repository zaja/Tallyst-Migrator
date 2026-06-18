<?php
/**
 * NodesExporter — exports the entire xf_node tree into nodes.jsonl.
 *
 * LOSSLESS: we keep the full hierarchy (parent_node_id, depth, lft/rgt nested set),
 * slug (node_name), description and type. Flattening 3->2 levels and mapping to Flarum
 * tags is done only at import time.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class NodesExporter extends AbstractExporter
{
    public function taskName(): string
    {
        return 'nodes';
    }

    public function outputFilename(): string
    {
        return 'nodes.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('node');
    }

    protected function baseSelect(): string
    {
        return 'SELECT * FROM ' . $this->db->quoteIdent($this->db->table('node'));
    }

    protected function keyExpression(): string
    {
        return 'node_id';
    }

    protected function keyColumn(): string
    {
        return 'node_id';
    }

    public function transform(array $row): ?array
    {
        return [
            'node_id' => (int) $row['node_id'],
            'title' => (string) ($row['title'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'node_name' => $row['node_name'] !== null && $row['node_name'] !== '' ? (string) $row['node_name'] : null,
            'node_type_id' => (string) ($row['node_type_id'] ?? ''),
            'parent_node_id' => (int) ($row['parent_node_id'] ?? 0),
            'display_order' => (int) ($row['display_order'] ?? 0),
            'display_in_list' => (int) ($row['display_in_list'] ?? 1) === 1,
            'depth' => (int) ($row['depth'] ?? 0),
            'lft' => (int) ($row['lft'] ?? 0),
            'rgt' => (int) ($row['rgt'] ?? 0),
        ];
    }
}
