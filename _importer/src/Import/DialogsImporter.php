<?php
/**
 * DialogsImporter — XF private conversations -> flarum/messages (dialogs).
 *
 * Source: conversations.jsonl + conversation_recipients.jsonl + conversation_messages.jsonl.
 * Target (flarum/messages): dialogs + dialog_messages + dialog_user.
 *
 * All messages between the same two people go into one dialog: see Support\DialogPlan,
 * which also says what is skipped.
 *
 * dialog.id = the lowest conversation_id of the pair, dialog_message.id = message_id.
 * number follows the time of the messages (Flarum sorts by it).
 *
 * The content is Markdown with the same placeholders as posts -> ContentRenderer.
 * The conversation title goes above the message where the subject changes.
 *
 * Run AFTER 'users' (needs the 'user' idmap) and after 'attachments' (PM
 * content may embed [[XF_ATTACH:id]]). Resume: cursor over conversation_messages.jsonl.
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\FlarumApp;
use XFIM\Support\ContentRenderer;
use XFIM\Support\DialogPlan;

final class DialogsImporter extends AbstractImporter
{
    private const BATCH = 200;

    /** @var array<int,int> xf_user_id => flarum_user_id */
    private array $userMap = [];
    private ContentRenderer $renderer;
    private DialogPlan $plan;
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
                $this->log('flarum/messages is not enabled — skipping.');
                return;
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

        $this->log('Matching conversations between the same people...');
        $this->plan = new DialogPlan($this->userMap);
        if ($skip === 0) {
            $this->createDialogs();
        }

        $total = $messages->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        // Stage C: messages -> dialog_messages.
        $attachments = \XFIM\BlobReader::attachmentsOf('conversation_message');
        $buffer = [];
        $processed = $skip;
        $inserted = 0;
        $line = $skip;

        foreach ($this->iterate($messages, $skip, $total) as [$line, $m]) {
            $processed++;
            $cid = (int) $m['conversation_id'];
            $dialog = $this->plan->dialogOf[$cid] ?? null;
            if ($dialog === null) {
                $this->auMsgOrphan++;
                continue;
            }

            $created = $this->dt((int) ($m['message_date'] ?? 0)) ?? date('Y-m-d H:i:s');

            $buffer[] = [
                'id' => (int) $m['message_id'],
                'dialog_id' => $dialog,
                'user_id' => $this->userMap[(int) ($m['user_id'] ?? 0)] ?? null,
                'content' => $this->renderer->render($this->plan->withTitle((int) $m['message_id'], (string) ($m['content'] ?? '')), $attachments[(int) $m['message_id']] ?? []),
                'number' => $this->plan->numberOf[(int) $m['message_id']],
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
        $this->log("Done: $inserted messages in " . count($this->plan->dialogs) . " dialogs ({$this->plan->merged} conversations joined); skipped: "
            . "{$this->plan->oneWay} without any answer, {$this->plan->tooFew} with <2 participants, {$this->plan->tooMany} group (>2).");
    }

    private function createDialogs(): void
    {
        $dialogBuffer = [];
        $userBuffer = [];
        foreach ($this->plan->dialogs as $id => $d) {
            $createdAt = $this->dt($d['start']) ?? date('Y-m-d H:i:s');
            $dialogBuffer[] = ['id' => $id, 'type' => 'direct', 'created_at' => $createdAt, 'updated_at' => $createdAt];
            foreach ($d['users'] as $user) {
                $userBuffer[] = [
                    'dialog_id' => $id,
                    'user_id' => $user,
                    'joined_at' => $createdAt,
                    'last_read_message_id' => $d['read'][$user],
                    'last_read_at' => $this->dt($d['read_at'][$user]),
                ];
            }
            if (count($dialogBuffer) >= self::BATCH) {
                $this->flushDialogs($dialogBuffer, $userBuffer);
            }
        }
        $this->flushDialogs($dialogBuffer, $userBuffer);
        $this->log('Created ' . count($this->plan->dialogs) . ' dialogs.');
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
                $this->db->table('dialog_user')->insertOrIgnore($chunk);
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

        // By number, not id: ids do not always follow the time
        $this->db->statement(
            "UPDATE $d d
             JOIN (SELECT dialog_id, MIN(number) AS f, MAX(number) AS l FROM $dm GROUP BY dialog_id) a ON a.dialog_id = d.id
             JOIN $dm mf ON mf.dialog_id = d.id AND mf.number = a.f
             JOIN $dm ml ON ml.dialog_id = d.id AND ml.number = a.l
             SET d.first_message_id = mf.id, d.last_message_id = ml.id"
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
        foreach ([
            ['conversations_joined', 'conversations between the same two people -> one dialog', $this->plan->merged],
            ['one_way', 'only one of the two people ever wrote -> skipped', $this->plan->oneWay],
            ['participants_lt2', 'conversation with <2 mapped participants (self/degenerate) -> skipped', $this->plan->tooFew],
            ['participants_gt2', 'group PM (>2 participants) -> skipped', $this->plan->tooMany],
            ['recipient_state_lost', 'XF "deleted" recipient state has no equivalent -> participant retained', $this->plan->deleted],
        ] as [$code, $text, $count]) {
            if ($count > 0) {
                $this->state->addAudit('dialogs', $code, $text, $count);
            }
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
