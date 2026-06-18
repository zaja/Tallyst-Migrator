<?php
/**
 * ConversationMessagesExporter — xf_conversation_message -> conversation_messages.jsonl.
 *
 * Same transformations as public posts: BBCode -> Markdown, [ATTACH]/[USER]/
 * [MEDIA] placeholders. Audit goes to a separate channel "pms".
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Bbcode\Markdown;
use XFFM\Database;
use XFFM\State;

final class ConversationMessagesExporter extends AbstractExporter
{
    private State $state;
    private Markdown $md;

    /** @var array<string,array{reason:string,count:int}> */
    private array $auditBuffer = [];

    private const AUDIT_CHANNEL = 'pms';

    public function __construct(Database $db, State $state)
    {
        parent::__construct($db);
        $this->state = $state;
        $this->md = new Markdown();
    }

    public function taskName(): string
    {
        return 'conversation_messages';
    }

    public function outputFilename(): string
    {
        return 'conversation_messages.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('conversation_message');
    }

    protected function baseSelect(): string
    {
        $m = $this->db->quoteIdent($this->db->table('conversation_message'));
        return 'SELECT message_id, conversation_id, user_id, username, message_date,'
            . ' message, attach_count'
            . ' FROM ' . $m;
    }

    protected function keyExpression(): string
    {
        return 'message_id';
    }

    protected function keyColumn(): string
    {
        return 'message_id';
    }

    public function transform(array $row): ?array
    {
        $res = $this->md->convert((string) ($row['message'] ?? ''));
        foreach ($res['audit'] as $a) {
            $tag = $a['tag'];
            if (!isset($this->auditBuffer[$tag])) {
                $this->auditBuffer[$tag] = ['reason' => $a['reason'], 'count' => 0];
            }
            $this->auditBuffer[$tag]['count']++;
        }

        return [
            'message_id' => (int) $row['message_id'],
            'conversation_id' => (int) $row['conversation_id'],
            'user_id' => (int) ($row['user_id'] ?? 0),
            'username' => (string) ($row['username'] ?? ''),
            'message_date' => (int) ($row['message_date'] ?? 0),
            'attach_count' => (int) ($row['attach_count'] ?? 0),
            'content' => $res['markdown'],
        ];
    }

    public function afterBatch(): void
    {
        if ($this->auditBuffer === []) {
            return;
        }
        foreach ($this->auditBuffer as $tag => $info) {
            $this->state->addAudit(self::AUDIT_CHANNEL, (string) $tag, (string) $info['reason'], (int) $info['count']);
        }
        $this->auditBuffer = [];
    }
}
