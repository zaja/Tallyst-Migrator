<?php
/**
 * Integrity\Validator — pre-export relation check (READ-ONLY).
 *
 * Detects "silent" errors before migration: posts that reference deleted
 * users, empty threads, orphan attachments, conversations without messages, etc.
 * The user sees and confirms the report before starting the export.
 *
 * Each check returns: key, label, status (ok|warn|error|info), count, detail.
 */

declare(strict_types=1);

namespace XFFM\Integrity;

use XFFM\Database;
use XFFM\State;

final class Validator
{
    private Database $db;
    private ?State $state;

    public function __construct(Database $db, ?State $state = null)
    {
        $this->db = $db;
        $this->state = $state;
    }

    /**
     * Run all checks.
     *
     * @return array{ok:bool,has_warnings:bool,checks:array<int,array<string,mixed>>,generated_at:int}
     */
    public function run(): array
    {
        $checks = [];
        $checks[] = $this->count('users', 'Users', 'user');
        $checks[] = $this->count('threads', 'Threads', 'thread');
        $checks[] = $this->count('posts', 'Posts', 'post');
        $checks[] = $this->count('conversations', 'PM conversations', 'conversation_master');
        $checks[] = $this->count('attachments', 'Attachments', 'attachment');

        $checks[] = $this->usersWithAvatar();
        $checks[] = $this->usersWithSignature();
        $checks[] = $this->gravatarUsers();

        $checks[] = $this->postsWithDeletedUsers();
        $checks[] = $this->postsInMissingThreads();
        $checks[] = $this->threadsInMissingNodes();
        $checks[] = $this->emptyThreads();
        $checks[] = $this->emptyConversations();
        $checks[] = $this->deletedPosts();
        $checks[] = $this->deletedThreads();
        $checks[] = $this->orphanAttachments();
        $checks[] = $this->missingAttachmentFiles();
        $checks[] = $this->missingAvatarFiles();
        $checks[] = $this->usersWithoutEmail();
        $checks[] = $this->nonBcryptPasswords();

        $ok = true;
        $hasWarn = false;
        foreach ($checks as $c) {
            if ($c['status'] === 'error') {
                $ok = false;
            }
            if ($c['status'] === 'warn') {
                $hasWarn = true;
            }
        }

        return [
            'ok' => $ok,
            'has_warnings' => $hasWarn,
            'checks' => $checks,
            'generated_at' => time(),
        ];
    }

    // --- Individual checks --------------------------------------------------

    private function count(string $key, string $label, string $table): array
    {
        return $this->row($key, $label, 'ok', $this->db->count($table), 'total');
    }

    private function postsWithDeletedUsers(): array
    {
        $p = $this->t('post');
        $u = $this->t('user');
        $n = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM {$p} p LEFT JOIN {$u} u ON u.user_id = p.user_id
             WHERE p.user_id > 0 AND u.user_id IS NULL"
        );
        return $this->row(
            'posts_deleted_users',
            'Posts referencing deleted users',
            $n > 0 ? 'warn' : 'ok',
            $n,
            $n > 0 ? 'will be assigned to "Deleted User" on import' : 'none'
        );
    }

    private function postsInMissingThreads(): array
    {
        $p = $this->t('post');
        $t = $this->t('thread');
        $n = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM {$p} p LEFT JOIN {$t} t ON t.thread_id = p.thread_id
             WHERE t.thread_id IS NULL"
        );
        return $this->row(
            'posts_missing_threads',
            'Posts without an existing thread',
            $n > 0 ? 'error' : 'ok',
            $n,
            $n > 0 ? 'orphaned posts — a decision is required (skip)' : 'none'
        );
    }

    private function threadsInMissingNodes(): array
    {
        $t = $this->t('thread');
        $nNode = $this->t('node');
        $n = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM {$t} t LEFT JOIN {$nNode} n ON n.node_id = t.node_id
             WHERE n.node_id IS NULL"
        );
        return $this->row(
            'threads_missing_nodes',
            'Threads without an existing forum (node)',
            $n > 0 ? 'error' : 'ok',
            $n,
            $n > 0 ? 'a decision is required' : 'none'
        );
    }

    private function emptyThreads(): array
    {
        $t = $this->t('thread');
        $p = $this->t('post');
        $n = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM {$t} t
             WHERE NOT EXISTS (SELECT 1 FROM {$p} p WHERE p.thread_id = t.thread_id)"
        );
        return $this->row(
            'empty_threads',
            'Threads without any posts',
            $n > 0 ? 'error' : 'ok',
            $n,
            $n > 0 ? 'a user decision is required (skip/placeholder)' : 'none'
        );
    }

    private function emptyConversations(): array
    {
        $c = $this->t('conversation_master');
        $m = $this->t('conversation_message');
        $n = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM {$c} c
             WHERE NOT EXISTS (SELECT 1 FROM {$m} m WHERE m.conversation_id = c.conversation_id)"
        );
        return $this->row(
            'empty_conversations',
            'PM conversations without messages',
            $n > 0 ? 'warn' : 'ok',
            $n,
            $n > 0 ? 'will be skipped' : 'none'
        );
    }

    private function deletedPosts(): array
    {
        $n = $this->db->count('post', "message_state = 'deleted'");
        return $this->row('deleted_posts', 'Soft-deleted posts', 'info', $n, 'import: hidden_at or skip (decision)');
    }

    private function deletedThreads(): array
    {
        $n = $this->db->count('thread', "discussion_state = 'deleted'");
        return $this->row('deleted_threads', 'Soft-deleted threads', 'info', $n, 'import: hidden_at or skip (decision)');
    }

    private function orphanAttachments(): array
    {
        $a = $this->t('attachment');
        $d = $this->t('attachment_data');
        $n = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM {$a} a LEFT JOIN {$d} d ON d.data_id = a.data_id
             WHERE d.data_id IS NULL"
        );
        return $this->row(
            'orphan_attachments',
            'Attachments without a data row',
            $n > 0 ? 'warn' : 'ok',
            $n,
            $n > 0 ? 'are skipped' : 'none'
        );
    }

    private function missingAttachmentFiles(): array
    {
        // Read from the export audit (populated by AttachmentsExporter).
        $count = 0;
        $detail = 'run the attachments export for the exact count';
        if ($this->state !== null) {
            foreach ($this->state->getAudit('attachments') as $a) {
                if ($a['tag'] === '_missing_on_disk') {
                    $count = $a['count'];
                }
            }
            $detail = $count > 0 ? 'physical files are missing -> they are skipped' : 'all files exist (as of the last export)';
        }
        return $this->row('missing_attachment_files', 'Attachments without a physical file', $count > 0 ? 'warn' : 'ok', $count, $detail);
    }

    private function usersWithAvatar(): array
    {
        $n = $this->db->count('user', 'avatar_date > 0');
        return $this->row(
            'users_with_avatar',
            'Users with an uploaded avatar',
            'info',
            $n,
            'exported to avatars.jsonl (manifest + rsync from data/avatars/)'
        );
    }

    private function usersWithSignature(): array
    {
        if (!$this->db->tableExists('user_profile')) {
            return $this->row(
                'users_with_signature',
                'Users with a signature',
                'info',
                0,
                'xf_user_profile does not exist — signatures are skipped'
            );
        }
        $n = $this->db->count('user_profile', "signature IS NOT NULL AND signature <> ''");
        return $this->row(
            'users_with_signature',
            'Users with a signature',
            'info',
            $n,
            'signatures -> Markdown in users.jsonl (audit channel: signatures)'
        );
    }

    private function gravatarUsers(): array
    {
        $n = 0;
        if (in_array('gravatar', $this->db->columns('user'), true)) {
            $n = $this->db->count('user', "gravatar <> ''");
        }
        return $this->row(
            'gravatar_users',
            'Users with a Gravatar',
            'info',
            $n,
            'the gravatar address is in users.jsonl (no local file)'
        );
    }

    private function missingAvatarFiles(): array
    {
        // Read from the export audit (populated by AvatarsExporter).
        $count = 0;
        $detail = 'run the avatars export for the exact count';
        if ($this->state !== null) {
            foreach ($this->state->getAudit('avatars') as $a) {
                if ($a['tag'] === '_missing_on_disk') {
                    $count = $a['count'];
                }
            }
            $detail = $count > 0 ? 'avatar files are missing -> they are skipped' : 'all avatar files exist (as of the last export)';
        }
        return $this->row('missing_avatar_files', 'Avatars without a physical file', $count > 0 ? 'warn' : 'ok', $count, $detail);
    }

    private function usersWithoutEmail(): array
    {
        $n = $this->db->count('user', "email = '' OR email IS NULL");
        return $this->row(
            'users_no_email',
            'Users without an email',
            $n > 0 ? 'warn' : 'ok',
            $n,
            $n > 0 ? 'Flarum requires an email — a decision is required (placeholder/skip)' : 'none'
        );
    }

    private function nonBcryptPasswords(): array
    {
        $a = $this->t('user_authenticate');
        $n = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM {$a} WHERE scheme_class NOT LIKE '%Core%'"
        );
        return $this->row(
            'non_bcrypt_passwords',
            'Users without a bcrypt password (vBulletin/NoPassword)',
            'info',
            $n,
            'need a dual-hash handler or a password reset on import'
        );
    }

    // --- Helpers -----------------------------------------------------------

    private function t(string $name): string
    {
        return $this->db->quoteIdent($this->db->table($name));
    }

    /**
     * @return array{key:string,label:string,status:string,count:int,detail:string}
     */
    private function row(string $key, string $label, string $status, int $count, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'count' => $count, 'detail' => $detail];
    }
}
