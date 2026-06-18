<?php
/**
 * ThreadsExporter — exports xf_thread into threads.jsonl.
 *
 * LOSSLESS: we keep the node, author, dates, sticky/locked/state, prefix,
 * first/last post pointers and counters. The ID is kept (thread_id -> discussion_id).
 * Lossy decisions (moderated/deleted -> hidden, prefix -> tag?) are left for import.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class ThreadsExporter extends AbstractExporter
{
    public function taskName(): string
    {
        return 'threads';
    }

    public function outputFilename(): string
    {
        return 'threads.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('thread');
    }

    protected function baseSelect(): string
    {
        $t = $this->db->quoteIdent($this->db->table('thread'));
        // Explicit columns (we avoid blob fields: tags, custom_fields, type_data).
        return 'SELECT thread_id, node_id, title, user_id, username, post_date,'
            . ' reply_count, view_count, sticky, discussion_state, discussion_open,'
            . ' discussion_type, first_post_id, last_post_id, last_post_date,'
            . ' last_post_user_id, prefix_id'
            . ' FROM ' . $t;
    }

    protected function keyExpression(): string
    {
        return 'thread_id';
    }

    protected function keyColumn(): string
    {
        return 'thread_id';
    }

    public function transform(array $row): ?array
    {
        return [
            'thread_id' => (int) $row['thread_id'],
            'node_id' => (int) $row['node_id'],
            'title' => (string) ($row['title'] ?? ''),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'username' => (string) ($row['username'] ?? ''),
            'post_date' => (int) ($row['post_date'] ?? 0),
            'reply_count' => (int) ($row['reply_count'] ?? 0),
            'view_count' => (int) ($row['view_count'] ?? 0),
            'is_sticky' => (int) ($row['sticky'] ?? 0) === 1,
            'is_locked' => (int) ($row['discussion_open'] ?? 1) === 0,
            'state' => (string) ($row['discussion_state'] ?? 'visible'),
            'discussion_type' => (string) ($row['discussion_type'] ?? ''),
            'first_post_id' => (int) ($row['first_post_id'] ?? 0),
            'last_post_id' => (int) ($row['last_post_id'] ?? 0),
            'last_post_date' => (int) ($row['last_post_date'] ?? 0),
            'last_post_user_id' => (int) ($row['last_post_user_id'] ?? 0),
            'prefix_id' => (int) ($row['prefix_id'] ?? 0),
        ];
    }
}
