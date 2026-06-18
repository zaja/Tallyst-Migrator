<?php
/**
 * PostsExporter — exports xf_post into posts.jsonl (largest volume, ~1M).
 *
 * Each post is transformed BBCode -> Markdown (AST parser). Attachments,
 * @user mentions and media embeds remain as stable placeholders that import
 * resolves. Transformation audit is aggregated into state and finally written
 * to audit.jsonl.
 *
 * The ID is kept (post_id -> post_id). The Markdown source goes into "content"; import
 * passes it through Flarum's TextFormatter (parse) before the INSERT.
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Bbcode\Markdown;
use XFFM\Database;
use XFFM\State;

final class PostsExporter extends AbstractExporter
{
    private State $state;
    private Markdown $md;

    /** Buffer of audit counters within a batch: tag => ['reason'=>r,'count'=>n]. */
    private array $auditBuffer = [];

    private const AUDIT_CHANNEL = 'posts';

    public function __construct(Database $db, State $state)
    {
        parent::__construct($db);
        $this->state = $state;
        $this->md = new Markdown();
    }

    public function taskName(): string
    {
        return 'posts';
    }

    public function outputFilename(): string
    {
        return 'posts.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('post');
    }

    protected function baseSelect(): string
    {
        $p = $this->db->quoteIdent($this->db->table('post'));
        // Explicit columns; we avoid blob fields (reactions, type_data, embed_metadata).
        return 'SELECT post_id, thread_id, user_id, username, post_date, message,'
            . ' message_state, position, attach_count,'
            . ' last_edit_date, last_edit_user_id, edit_count,'
            . ' warning_id, warning_message'
            . ' FROM ' . $p;
    }

    protected function keyExpression(): string
    {
        return 'post_id';
    }

    protected function keyColumn(): string
    {
        return 'post_id';
    }

    public function transform(array $row): ?array
    {
        $message = (string) ($row['message'] ?? '');
        $res = $this->md->convert($message);

        // Aggregate audit into the buffer (flush to state happens in afterBatch()).
        foreach ($res['audit'] as $a) {
            $tag = $a['tag'];
            if (!isset($this->auditBuffer[$tag])) {
                $this->auditBuffer[$tag] = ['reason' => $a['reason'], 'count' => 0];
            }
            $this->auditBuffer[$tag]['count']++;
        }

        $warningId = (int) ($row['warning_id'] ?? 0);
        if ($warningId > 0) {
            // Warning post (SV/WarningImprovements) has no Flarum equivalent.
            $this->auditBuffer['_warning_post'] = [
                'reason' => 'post is a warning notice (no Flarum equivalent, goal: skip/audit)',
                'count' => ($this->auditBuffer['_warning_post']['count'] ?? 0) + 1,
            ];
        }

        return [
            'post_id' => (int) $row['post_id'],
            'thread_id' => (int) $row['thread_id'],
            'user_id' => (int) ($row['user_id'] ?? 0),
            'username' => (string) ($row['username'] ?? ''),
            'post_date' => (int) ($row['post_date'] ?? 0),
            'position' => (int) ($row['position'] ?? 0),
            'state' => (string) ($row['message_state'] ?? 'visible'),
            'attach_count' => (int) ($row['attach_count'] ?? 0),
            'content' => $res['markdown'],
            'edit_count' => (int) ($row['edit_count'] ?? 0),
            'last_edit_date' => (int) ($row['last_edit_date'] ?? 0),
            'last_edit_user_id' => (int) ($row['last_edit_user_id'] ?? 0),
            'warning_id' => $warningId,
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

    public function finalize(): void
    {
        // Flush any remainder and then write the aggregated audit.jsonl (all
        // transform channels; see AuditFile). Independent of exporter order.
        $this->afterBatch();
        AuditFile::write($this->state);
    }
}
