<?php
/**
 * PostsImporter — posts.jsonl -> Flarum posts (type=comment) + backfill
 * discussions.first_post_id/last_post_id/last_post_number/last_posted_*.
 *
 * Content: the exporter provided Markdown with placeholders that we resolve here:
 *  - [[XF_USER:id|name]]     -> @"name"#{flarumId}  (Flarum mention)
 *  - [[XF_ATTACH:id]]        -> fof/upload BBCode ([upl-image-preview]/[upl-text-preview])
 *  - [[XF_MEDIA:site:id]]    -> clickable URL (youtube/vimeo/...)
 * Then TextFormatter->parse(Markdown) -> XML which is stored in posts.content.
 *
 * number (unique per discussion; there is UNIQUE(discussion_id, number)):
 * a counter per discussion in reading order (the file is monotonic by post_id =
 * chronological). Resume-safe: on resume it preloads MAX(number) from the database.
 *
 * state: 'deleted' -> hidden_at; 'moderated' -> awaiting approval; otherwise visible.
 *
 * Written with the raw query builder (without Eloquent events). Recount/reindex at the end.
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\FlarumApp;
use XFIM\Support\ContentRenderer;

final class PostsImporter extends AbstractImporter
{
    private const BATCH = 100;
    private const LOG_EVERY = 50000;

    private ContentRenderer $renderer;
    /** @var array<int,int> xf_user_id => flarum_id */
    private array $userMap = [];
    /** @var array<int,bool> existing discussions (id => true) */
    private array $discussions = [];
    /** @var array<int,int> discussion_id => last assigned number */
    private array $counter = [];

    private int $auOrphan = 0;

    public function name(): string
    {
        return 'posts';
    }

    public function run(): void
    {
        $reader = $this->reader('posts.jsonl');
        if (!$reader->exists()) {
            $this->log('posts.jsonl does not exist — skipping.');
            return;
        }

        $this->userMap = $this->state->getMap('user');
        if ($this->userMap === []) {
            throw new \RuntimeException('No user mapping — run "users" before "posts".');
        }
        $this->renderer = new ContentRenderer(
            FlarumApp::formatter(),
            $this->userMap,
            $this->state->getAttachMap()
        );

        foreach ($this->db->table('discussions')->pluck('id') as $id) {
            $this->discussions[(int) $id] = true;
        }
        $this->log('Loaded: ' . count($this->userMap) . ' users, ' . $this->state->countAttachMap()
            . ' attachments, ' . count($this->discussions) . ' discussions.');

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;

        // Resume: preload the existing MAX(number) per discussion.
        if ($skip > 0) {
            foreach ($this->db->table('posts')->where('type', 'comment')
                         ->selectRaw('discussion_id, MAX(number) AS m')->groupBy('discussion_id')->get() as $r) {
                $this->counter[(int) $r->discussion_id] = (int) $r->m;
            }
            $this->log('Resume: preloaded ' . count($this->counter) . ' counters.');
        }

        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        $missing = $this->missingColumns('posts');
        $attachments = \XFIM\BlobReader::attachmentsOf('post');
        $buffer = [];
        $processed = $skip;
        $inserted = 0;
        $skipped = 0;
        $line = $skip;

        foreach ($this->iterate($reader, $skip, $total) as [$line, $row]) {
            $discId = (int) $row['thread_id'];
            $processed++;

            if (!isset($this->discussions[$discId])) {
                $this->auOrphan++;
                $skipped++;
                continue;
            }

            $postId = (int) $row['post_id'];
            $number = ($this->counter[$discId] ?? 0) + 1;
            $this->counter[$discId] = $number;

            $createdAt = $this->dt((int) ($row['post_date'] ?? 0)) ?? date('Y-m-d H:i:s');
            $state = (string) ($row['state'] ?? 'visible');
            // Without flarum/approval there is no approval queue: hide it instead of publishing it
            $deleted = $state === 'deleted' || ($state === 'moderated' && isset($missing['is_approved']));
            $isApproved = $state === 'moderated' && !$deleted ? 0 : 1;

            $edited = (int) ($row['edit_count'] ?? 0) > 0 && (int) ($row['last_edit_date'] ?? 0) > 0;

            $buffer[] = array_diff_key([
                'id' => $postId,
                'discussion_id' => $discId,
                'number' => $number,
                'created_at' => $createdAt,
                'user_id' => $this->mapUser((int) ($row['user_id'] ?? 0)),
                'type' => 'comment',
                'content' => $this->renderer->render((string) ($row['content'] ?? ''), $attachments[$postId] ?? []),
                'edited_at' => $edited ? $this->dt((int) $row['last_edit_date']) : null,
                'edited_user_id' => $edited ? $this->mapUser((int) ($row['last_edit_user_id'] ?? 0)) : null,
                'hidden_at' => $deleted ? $createdAt : null,
                'hidden_user_id' => null,
                'ip_address' => null,
                'is_private' => 1 - $isApproved, // as flarum/approval does
                'is_approved' => $isApproved,
            ], $missing);

            $inserted++;

            if (count($buffer) >= self::BATCH) {
                $this->flush($buffer, $processed, $line);
            }
            if ($processed % self::LOG_EVERY === 0) {
                $this->log("...$processed / $total");
            }
        }

        $this->flush($buffer, $processed, $line);
        $this->writeAudits();

        $this->log('Backfill of discussion pointers...');
        $this->backfillDiscussions();

        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $inserted posts imported, $skipped skipped (of $total).");
    }

    /**
     * @param array<int,array<string,mixed>> $buffer
     */
    private function flush(array &$buffer, int $processed, int $line): void
    {
        if ($buffer === []) {
            return;
        }
        $this->db->table('posts')->insert($buffer);
        $this->state->updateTask($this->name(), 'running', $processed, $line);
        $buffer = [];
    }

    /**
     * Set first/last pointers + a provisional comment_count from the imported posts.
     * (The authoritative recount is done by the 'recount' phase at the end.)
     */
    private function backfillDiscussions(): void
    {
        $prefix = $this->db->getTablePrefix();
        $d = $prefix . 'discussions';
        $p = $prefix . 'posts';

        // first/last_post_id + comment_count (visible comments only).
        $this->db->statement(
            "UPDATE $d d
             JOIN (
                SELECT discussion_id, MIN(id) AS fid, MAX(id) AS lid, COUNT(*) AS cnt
                FROM $p WHERE type = 'comment' AND hidden_at IS NULL
                GROUP BY discussion_id
             ) a ON a.discussion_id = d.id
             SET d.first_post_id = a.fid, d.last_post_id = a.lid, d.comment_count = a.cnt"
        );

        // last_post_number / last_posted_at / last_posted_user_id from the last post.
        $this->db->statement(
            "UPDATE $d d
             JOIN $p p ON p.id = d.last_post_id
             SET d.last_post_number = p.number,
                 d.last_posted_at = p.created_at,
                 d.last_posted_user_id = p.user_id"
        );
    }

    private function writeAudits(): void
    {
        if ($this->auOrphan > 0) {
            $this->state->addAudit('posts', 'orphan_post',
                'post without an existing discussion -> skipped', $this->auOrphan);
        }
        if ($this->renderer->addedAttach > 0) {
            $this->state->addAudit('posts', 'attach_added_below',
                'attachment not placed in the text -> shown at the end of the post, as in XF', $this->renderer->addedAttach);
        }
        if ($this->renderer->missingAttach > 0) {
            $this->state->addAudit('posts', 'attach_missing',
                'XF_ATTACH without a mapped attachment -> removed from content', $this->renderer->missingAttach);
        }
        if ($this->renderer->unmappedUser > 0) {
            $this->state->addAudit('posts', 'mention_unmapped',
                'XF_USER without a mapped user -> plain text', $this->renderer->unmappedUser);
        }
        if ($this->renderer->parseFail > 0) {
            $this->state->addAudit('posts', 'parse_failed',
                'TextFormatter parse failed -> fallback', $this->renderer->parseFail);
        }
    }

    private function mapUser(int $xfUserId): ?int
    {
        if ($xfUserId <= 0) {
            return null;
        }
        return $this->userMap[$xfUserId] ?? null;
    }
}
