<?php
/**
 * ConversationRecipientsExporter — xf_conversation_recipient -> conversation_recipients.jsonl.
 *
 * CRITICAL for Byobu: recipient_state ("active"/"deleted"/"deleted_ignored")
 * must be carried over, otherwise conversations the user has left would resurface
 * as new/unread in the Flarum inbox.
 *
 * The table has a composite PK (conversation_id, user_id) without a single
 * auto-id, so we keyset by conversation_id while constraining to whole
 * conversations (max 7 recipients per conversation => we never split a conversation).
 */

declare(strict_types=1);

namespace XFFM\Export;

final class ConversationRecipientsExporter extends AbstractExporter
{
    public function taskName(): string
    {
        return 'conversation_recipients';
    }

    public function outputFilename(): string
    {
        return 'conversation_recipients.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('conversation_recipient');
    }

    protected function baseSelect(): string
    {
        return ''; // not used (fetchRows is overridden)
    }

    protected function keyExpression(): string
    {
        return 'conversation_id';
    }

    protected function keyColumn(): string
    {
        return 'conversation_id';
    }

    /**
     * Fetch ALL recipients for the next up to $limit distinct conversations
     * with conversation_id > $afterKey. This way we never split a conversation
     * across chunks, and the cursor (max conversation_id) is always fully processed.
     */
    public function fetchRows(int $afterKey, int $limit): array
    {
        $tbl = $this->db->quoteIdent($this->db->table('conversation_recipient'));
        $sql = 'SELECT conversation_id, user_id, recipient_state, last_read_date'
            . ' FROM ' . $tbl
            . ' WHERE conversation_id > :afterKey'
            . ' AND conversation_id <= ('
            . '   SELECT COALESCE(MAX(c), 0) FROM ('
            . '     SELECT DISTINCT conversation_id c FROM ' . $tbl
            . '     WHERE conversation_id > :afterKey2 ORDER BY conversation_id LIMIT :lim'
            . '   ) t'
            . ' )'
            . ' ORDER BY conversation_id, user_id';

        $stmt = $this->db->prepareRead($sql);
        $stmt->bindValue(':afterKey', $afterKey, \PDO::PARAM_INT);
        $stmt->bindValue(':afterKey2', $afterKey, \PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function transform(array $row): ?array
    {
        return [
            'conversation_id' => (int) $row['conversation_id'],
            'user_id' => (int) $row['user_id'],
            'recipient_state' => (string) ($row['recipient_state'] ?? 'active'),
            'last_read_date' => (int) ($row['last_read_date'] ?? 0),
        ];
    }
}
