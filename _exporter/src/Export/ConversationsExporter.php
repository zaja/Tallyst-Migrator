<?php
/**
 * ConversationsExporter — xf_conversation_master -> conversations.jsonl.
 *
 * Maps to Flarum private discussions (fof/byobu) on import.
 * LOSSLESS: creator, title, dates, first/last message, counters, open state.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class ConversationsExporter extends AbstractExporter
{
    public function taskName(): string
    {
        return 'conversations';
    }

    public function outputFilename(): string
    {
        return 'conversations.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('conversation_master');
    }

    protected function baseSelect(): string
    {
        $c = $this->db->quoteIdent($this->db->table('conversation_master'));
        return 'SELECT conversation_id, title, user_id, username, start_date,'
            . ' open_invite, conversation_open, reply_count, recipient_count,'
            . ' first_message_id, last_message_id, last_message_date, last_message_user_id'
            . ' FROM ' . $c;
    }

    protected function keyExpression(): string
    {
        return 'conversation_id';
    }

    protected function keyColumn(): string
    {
        return 'conversation_id';
    }

    public function transform(array $row): ?array
    {
        return [
            'conversation_id' => (int) $row['conversation_id'],
            'title' => (string) ($row['title'] ?? ''),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'username' => (string) ($row['username'] ?? ''),
            'start_date' => (int) ($row['start_date'] ?? 0),
            'open_invite' => (int) ($row['open_invite'] ?? 0) === 1,
            'is_open' => (int) ($row['conversation_open'] ?? 1) === 1,
            'reply_count' => (int) ($row['reply_count'] ?? 0),
            'recipient_count' => (int) ($row['recipient_count'] ?? 0),
            'first_message_id' => (int) ($row['first_message_id'] ?? 0),
            'last_message_id' => (int) ($row['last_message_id'] ?? 0),
            'last_message_date' => (int) ($row['last_message_date'] ?? 0),
            'last_message_user_id' => (int) ($row['last_message_user_id'] ?? 0),
        ];
    }
}
