<?php
/**
 * DialogsImporter — XF private conversations -> flarum/messages (dialogs).
 *
 * Source: conversations.jsonl + conversation_recipients.jsonl + conversation_messages.jsonl.
 * Target (flarum/messages): dialogs + dialog_messages + dialog_user.
 *
 * A Flarum "dialog" is STRICTLY 1-on-1 (type='direct', exactly 2 participants). Therefore:
 *  - conversations with exactly 2 distinct (mapped) participants -> dialog,
 *  - <2 (degenerate/self) and >2 (group PM) -> skip + audit.
 *
 * ID preservation: dialog.id = conversation_id, dialog_message.id = message_id
 * (the tables are empty at the start). first/last_message_id is backfilled from the messages
 * (avoids the circular FK dialogs<->dialog_messages). number per dialog is computed
 * manually (the raw insert bypasses the Eloquent 'creating' event that would otherwise set it).
 *
 * The PM content is Markdown with the same placeholders as posts -> ContentRenderer.
 * The conversation title has NO equivalent in the dialogs schema -> it is discarded (audit).
 *
 * Run AFTER 'users' (needs the 'user' idmap) and after 'attachments' (PM
 * content may embed [[XF_ATTACH:id]]). Resume: cursor over conversation_messages.jsonl.
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\FlarumApp;
use XFIM\Support\ContentRenderer;

final class DialogsImporter extends AbstractImporter
{
    private const BATCH = 200;

    /** @var array<int,int> xf_user_id => flarum_user_id */
    private array $userMap = [];
    private ContentRenderer $renderer;
    /** @var array<int,bool> eligible conversation_id (== dialog_id) => true */
    private array $eligible = [];
    /** @var array<int,int> dialog_id => last assigned number */
    private array $counter = [];

    private int $auSingleMessage = 0;
    private int $auSkipLt2 = 0;
    private int $auSkipGt2 = 0;
    private int $auTitleDropped = 0;
    private int $auDeletedRecip = 0;
    private int $auMsgOrphan = 0;

    public function name(): string
    {
        return 'dialogs';
    }

    public function run(): void
    {
        $messages = $this->reader('conversation_messages.jsonl');
        if (!$messages->exists()) {
            $this->log('conversation_messages.jsonl does not exist — skipping.');
            return;
        }

        $schema = $this->db->getSchemaBuilder();
        foreach (['dialogs', 'dialog_messages', 'dialog_user'] as $t) {
            if (!$schema->hasTable($t)) {
                throw new \RuntimeException("Table $t does not exist — is the flarum/messages extension enabled?");
            }
        }

        $this->userMap = $this->state->getMap('user');
        if ($this->userMap === []) {
            throw new \RuntimeException('No user mapping — run "users" before "dialogs".');
        }
        $this->renderer = new ContentRenderer(
            FlarumApp::formatter(),
            $this->userMap,
            $this->state->getAttachMap()
        );

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;

        if ($skip === 0) {
            // Fresh start: create dialogs + memberships, build the eligible set in memory.
            $this->createDialogs();
        } else {
            // Resume: eligible set + counters from the database.
            foreach ($this->db->table('dialogs')->pluck('id') as $id) {
                $this->eligible[(int) $id] = true;
            }
            foreach ($this->db->table('dialog_messages')
                         ->selectRaw('dialog_id, MAX(number) AS m')->groupBy('dialog_id')->get() as $r) {
                $this->counter[(int) $r->dialog_id] = (int) $r->m;
            }
            $this->log('Resume: ' . count($this->eligible) . ' dialogs, ' . count($this->counter) . ' counters.');
        }

        $total = $messages->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        // Stage C: messages -> dialog_messages.
        $buffer = [];
        $processed = $skip;
        $inserted = 0;
        $line = $skip;

        foreach ($this->iterate($messages, $skip, $total) as [$line, $m]) {
            $processed++;
            $cid = (int) $m['conversation_id'];
            if (!isset($this->eligible[$cid])) {
                $this->auMsgOrphan++;
                continue;
            }

            $number = ($this->counter[$cid] ?? 0) + 1;
            $this->counter[$cid] = $number;
            $created = $this->dt((int) ($m['message_date'] ?? 0)) ?? date('Y-m-d H:i:s');

            $buffer[] = [
                'id' => (int) $m['message_id'],
                'dialog_id' => $cid,
                'user_id' => $this->userMap[(int) ($m['user_id'] ?? 0)] ?? null,
                'content' => $this->renderer->render((string) ($m['content'] ?? '')),
                'number' => $number,
                'created_at' => $created,
                'updated_at' => $created,
            ];
            $inserted++;

            if (count($buffer) >= self::BATCH) {
                $this->flushMessages($buffer, $processed, $line);
            }
        }
        $this->flushMessages($buffer, $processed, $line);

        // Stage D: backfill dialog pointers from the messages.
        $this->log('Backfill of dialog pointers...');
        $this->backfillDialogs();

        $this->writeAudits();
        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $inserted messages in " . count($this->eligible) . " dialogs; skipped: "
            . "$this->auSingleMessage without replies, $this->auSkipLt2 with <2 participants, $this->auSkipGt2 group (>2).");
    }

    /**
     * Stage A+B: load participants from recipients, then stream conversations.jsonl ->
     * dialogs + dialog_user (only exactly 2 mapped participants).
     */
    private function createDialogs(): void
    {
        // Stage A: conversation_id => list[ [xf_user_id, state, last_read_date] ]
        $recips = [];
        $recReader = $this->reader('conversation_recipients.jsonl');
        if ($recReader->exists()) {
            foreach ($recReader->each() as [, $r]) {
                $cid = (int) ($r['conversation_id'] ?? 0);
                $recips[$cid][] = [
                    (int) ($r['user_id'] ?? 0),
                    (string) ($r['recipient_state'] ?? ''),
                    (int) ($r['last_read_date'] ?? 0),
                ];
            }
        }
        $this->log('Loaded participants for ' . count($recips) . ' conversations.');

        $convReader = $this->reader('conversations.jsonl');
        if (!$convReader->exists()) {
            throw new \RuntimeException('conversations.jsonl does not exist — required for creating dialogs.');
        }

        $dialogBuffer = [];
        $userBuffer = [];

        foreach ($convReader->each() as [, $c]) {
            $cid = (int) $c['conversation_id'];
            $starter = (int) ($c['user_id'] ?? 0);
            $startDate = (int) ($c['start_date'] ?? 0);
            $lastMsgDate = (int) ($c['last_message_date'] ?? 0);
            $lastMsgId = (int) ($c['last_message_id'] ?? 0);

            // We import ONLY conversations with an actual exchange (>=1 reply).
            // flarum/messages is a DM model (without conversation titles), so
            // single-message PMs would clutter the inbox with the same sender name.
            if ((int) ($c['reply_count'] ?? 0) < 1) {
                $this->auSingleMessage++;
                continue;
            }

            // Gather XF participants (starter + recipients) and their read-info.
            $xfUsers = [$starter];
            $readBy = [];   // xf_user_id => last_read_date
            $stateBy = [];  // xf_user_id => recipient_state
            foreach ($recips[$cid] ?? [] as [$uid, $st, $lrd]) {
                $xfUsers[] = $uid;
                $readBy[$uid] = $lrd;
                $stateBy[$uid] = $st;
            }

            // Map to Flarum, keep the first XF by Flarum id (for read-info).
            $flToXf = [];
            foreach (array_unique($xfUsers) as $xu) {
                $f = $this->userMap[$xu] ?? null;
                if ($f !== null && !isset($flToXf[$f])) {
                    $flToXf[$f] = $xu;
                }
            }

            $distinct = array_keys($flToXf);
            if (count($distinct) < 2) {
                $this->auSkipLt2++;
                continue;
            }
            if (count($distinct) > 2) {
                $this->auSkipGt2++;
                continue;
            }

            $this->eligible[$cid] = true;
            if (trim((string) ($c['title'] ?? '')) !== '') {
                $this->auTitleDropped++;
            }

            $createdAt = $this->dt($startDate) ?? date('Y-m-d H:i:s');
            $dialogBuffer[] = [
                'id' => $cid,
                'type' => 'direct',
                'first_message_id' => null,
                'last_message_id' => null,
                'last_message_at' => null,
                'last_message_user_id' => null,
                'created_at' => $createdAt,
                'updated_at' => $this->dt($lastMsgDate) ?? $createdAt,
            ];

            foreach ($distinct as $fid) {
                $xu = $flToXf[$fid];
                // The starter is often not in recipients -> assume they read everything.
                $lrd = $readBy[$xu] ?? $lastMsgDate;
                // Unread heuristic: read up to the last message if they read after it.
                $lastRead = ($lastMsgId > 0 && $lrd >= $lastMsgDate) ? $lastMsgId : 0;
                $userBuffer[] = [
                    'dialog_id' => $cid,
                    'user_id' => $fid,
                    'joined_at' => $createdAt,
                    'last_read_message_id' => $lastRead,
                    'last_read_at' => $this->dt($lrd),
                ];
                if (isset($stateBy[$xu]) && str_starts_with($stateBy[$xu], 'deleted')) {
                    $this->auDeletedRecip++;
                }
            }

            if (count($dialogBuffer) >= self::BATCH) {
                $this->flushDialogs($dialogBuffer, $userBuffer);
            }
        }
        $this->flushDialogs($dialogBuffer, $userBuffer);
        $this->log('Created ' . count($this->eligible) . ' dialogs (direct).');
    }

    /**
     * @param array<int,array<string,mixed>> $dialogBuffer
     * @param array<int,array<string,mixed>> $userBuffer
     */
    private function flushDialogs(array &$dialogBuffer, array &$userBuffer): void
    {
        if ($dialogBuffer === [] && $userBuffer === []) {
            return;
        }
        $this->db->transaction(function () use (&$dialogBuffer, &$userBuffer) {
            foreach (array_chunk($dialogBuffer, 200) as $chunk) {
                // insertOrIgnore: PK id -> safe on a repeated fresh start (without a reset).
                $this->db->table('dialogs')->insertOrIgnore($chunk);
            }
            foreach (array_chunk($userBuffer, 500) as $chunk) {
                $this->db->table('dialog_user')->insert($chunk);
            }
        });
        $dialogBuffer = [];
        $userBuffer = [];
    }

    /**
     * @param array<int,array<string,mixed>> $buffer
     */
    private function flushMessages(array &$buffer, int $processed, int $line): void
    {
        if ($buffer === []) {
            return;
        }
        // insertOrIgnore: PK id -> resume-safe (skip already imported messages).
        $this->db->table('dialog_messages')->insertOrIgnore($buffer);
        $this->state->updateTask($this->name(), 'running', $processed, $line);
        $buffer = [];
    }

    /**
     * Set first/last_message_id + last_message_at/user from the actually imported
     * messages (authoritative; avoids a dangling FK on first/last_message_id).
     */
    private function backfillDialogs(): void
    {
        $prefix = $this->db->getTablePrefix();
        $d = $prefix . 'dialogs';
        $dm = $prefix . 'dialog_messages';

        $this->db->statement(
            "UPDATE $d d
             JOIN (
                SELECT dialog_id, MIN(id) AS fid, MAX(id) AS lid
                FROM $dm GROUP BY dialog_id
             ) a ON a.dialog_id = d.id
             SET d.first_message_id = a.fid, d.last_message_id = a.lid"
        );

        $this->db->statement(
            "UPDATE $d d
             JOIN $dm m ON m.id = d.last_message_id
             SET d.last_message_at = m.created_at,
                 d.last_message_user_id = m.user_id,
                 d.updated_at = m.created_at"
        );
    }

    private function writeAudits(): void
    {
        if ($this->auSingleMessage > 0) {
            $this->state->addAudit('dialogs', 'single_message',
                'conversation without any reply (reply_count=0) -> skipped', $this->auSingleMessage);
        }
        if ($this->auSkipLt2 > 0) {
            $this->state->addAudit('dialogs', 'participants_lt2',
                'conversation with <2 mapped participants (self/degenerate) -> skipped', $this->auSkipLt2);
        }
        if ($this->auSkipGt2 > 0) {
            $this->state->addAudit('dialogs', 'participants_gt2',
                'group PM (>2 participants) -> skipped (a Flarum dialog is 1-on-1)', $this->auSkipGt2);
        }
        if ($this->auTitleDropped > 0) {
            $this->state->addAudit('dialogs', 'title_dropped',
                'conversation title has no equivalent in the dialogs schema -> discarded', $this->auTitleDropped);
        }
        if ($this->auDeletedRecip > 0) {
            $this->state->addAudit('dialogs', 'recipient_state_lost',
                'XF "deleted" recipient state has no equivalent -> participant retained', $this->auDeletedRecip);
        }
        if ($this->auMsgOrphan > 0) {
            $this->state->addAudit('dialogs', 'message_orphan',
                'message belongs to a skipped conversation -> skipped', $this->auMsgOrphan);
        }
        if ($this->renderer->unmappedUser > 0) {
            $this->state->addAudit('dialogs', 'mention_unmapped',
                'XF_USER without a mapped user -> plain text', $this->renderer->unmappedUser);
        }
        if ($this->renderer->missingAttach > 0) {
            $this->state->addAudit('dialogs', 'attach_missing',
                'XF_ATTACH without a mapped attachment -> removed from content', $this->renderer->missingAttach);
        }
        if ($this->renderer->parseFail > 0) {
            $this->state->addAudit('dialogs', 'parse_failed',
                'TextFormatter parse failed -> fallback', $this->renderer->parseFail);
        }
    }
}
