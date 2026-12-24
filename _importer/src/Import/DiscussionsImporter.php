<?php
/**
 * DiscussionsImporter — threads.jsonl -> Flarum discussions (+ discussion_tag).
 *
 * Mapping:
 *  - id = thread_id (preserved), title, user_id (via idmap), dates, first/last
 *    post pointers (post ids are preserved in the posts phase).
 *  - state: 'deleted' -> hidden_at; 'moderated' -> is_approved=0; otherwise visible.
 *  - is_sticky / is_locked from the export.
 *  - EMPTY threads (without a first post) -> skip + audit.
 *
 * Tagging (Flarum requires a primary tag): a thread receives its forum tag (= node_id)
 * AND its primary tag ancestor (if the forum tag is a child). If the node has no tag
 * (e.g. Page), fall back to the seed tag 'General' (id=1) + audit.
 *
 * Counters (comment_count etc.) are approximate; an exact recount runs at the end.
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\Support\Slug;

final class DiscussionsImporter extends AbstractImporter
{
    private const BATCH = 1000;

    public function name(): string
    {
        return 'discussions';
    }

    public function run(): void
    {
        $reader = $this->reader('threads.jsonl');
        if (!$reader->exists()) {
            $this->log('threads.jsonl does not exist — skipping.');
            return;
        }

        $userMap = $this->state->getMap('user'); // xf_user_id => flarum_id
        if ($userMap === []) {
            throw new \RuntimeException('No user mapping — run "users" before "discussions".');
        }

        // tag_id => parent_id (null if primary). Tag id == node_id.
        $tagParent = [];
        foreach ($this->db->table('tags')->get(['id', 'parent_id']) as $t) {
            $tagParent[(int) $t->id] = $t->parent_id !== null ? (int) $t->parent_id : null;
        }
        $missing = $this->missingColumns('discussions');

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;
        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        $discBuffer = [];
        $tagBuffer = [];
        $processed = $skip;
        $inserted = 0;
        $skipped = 0;
        $line = $skip;

        foreach ($this->iterate($reader, $skip, $total) as [$line, $row]) {
            $threadId = (int) $row['thread_id'];
            $firstPostId = (int) ($row['first_post_id'] ?? 0);

            // Empty threads (without a first post) -> skip.
            if ($firstPostId <= 0) {
                $this->state->addAudit('discussions', 'empty_thread_skipped',
                    'thread without a first post -> skipped', 1);
                $skipped++;
                $processed++;
                continue;
            }

            // Redirect threads (moved threads) have no real posts -> skip.
            if (($row['discussion_type'] ?? '') === 'redirect') {
                $this->state->addAudit('discussions', 'redirect_thread_skipped',
                    'redirect thread (without posts) -> skipped', 1);
                $skipped++;
                $processed++;
                continue;
            }

            $state = (string) ($row['state'] ?? 'visible');
            $createdAt = $this->dt((int) ($row['post_date'] ?? 0)) ?? date('Y-m-d H:i:s');
            $replyCount = (int) ($row['reply_count'] ?? 0);
            $commentCount = $replyCount + 1; // first post + replies (recount later)

            $hiddenAt = null;
            $isApproved = 1;
            // Without flarum/approval there is no approval queue: hide it instead of publishing it
            if ($state === 'deleted' || ($state === 'moderated' && isset($missing['is_approved']))) {
                $hiddenAt = $this->dt((int) ($row['last_post_date'] ?? $row['post_date'] ?? 0)) ?? $createdAt;
            } elseif ($state === 'moderated') {
                $isApproved = 0;
            }

            $title = trim((string) ($row['title'] ?? '')) ?: '(no title)';

            $discBuffer[] = array_diff_key([
                'id' => $threadId,
                'title' => mb_substr($title, 0, 200),
                'comment_count' => $commentCount,
                'participant_count' => 0,
                'created_at' => $createdAt,
                'user_id' => $this->mapUser($userMap, (int) ($row['user_id'] ?? 0)),
                // first_post_id/last_post_id have FK -> posts.id; posts are imported
                // LATER, so we leave them NULL and backfill them in the 'posts' phase.
                'first_post_id' => null,
                'last_posted_at' => $this->dt((int) ($row['last_post_date'] ?? 0)),
                'last_posted_user_id' => $this->mapUser($userMap, (int) ($row['last_post_user_id'] ?? 0)),
                'last_post_id' => null,
                'last_post_number' => null,
                'hidden_at' => $hiddenAt,
                'hidden_user_id' => null,
                'slug' => mb_substr(Slug::make($title), 0, 255),
                'is_private' => 1 - $isApproved, // as flarum/approval does
                'is_approved' => $isApproved,
                'is_sticky' => !empty($row['is_sticky']) ? 1 : 0,
                'is_locked' => !empty($row['is_locked']) ? 1 : 0,
            ], $missing);

            // Tags: forum tag (= node_id) + primary ancestor.
            $nodeId = (int) ($row['node_id'] ?? 0);
            foreach ($this->tagsForNode($nodeId, $tagParent) as $tagId) {
                $tagBuffer[] = [
                    'discussion_id' => $threadId,
                    'tag_id' => $tagId,
                    'created_at' => $createdAt,
                ];
            }

            $inserted++;
            $processed++;

            if (count($discBuffer) >= self::BATCH) {
                $this->flush($discBuffer, $tagBuffer, $processed, $line);
            }
        }

        $this->flush($discBuffer, $tagBuffer, $processed, $line);
        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $processed processed ($inserted discussions, $skipped skipped).");
    }

    /**
     * @param array<int,array<string,mixed>> $discBuffer
     * @param array<int,array<string,mixed>> $tagBuffer
     */
    private function flush(array &$discBuffer, array &$tagBuffer, int $processed, int $line): void
    {
        if ($discBuffer === [] && $tagBuffer === []) {
            return;
        }
        $this->db->transaction(function () use (&$discBuffer, &$tagBuffer) {
            foreach (array_chunk($discBuffer, 200) as $chunk) {
                $this->db->table('discussions')->insert($chunk);
            }
            foreach (array_chunk($tagBuffer, 500) as $chunk) {
                $this->db->table('discussion_tag')->insertOrIgnore($chunk);
            }
        });
        $this->state->updateTask($this->name(), 'running', $processed, $line);
        $discBuffer = [];
        $tagBuffer = [];
    }

    /**
     * Return the list of tag_id for a thread: forum tag + its primary ancestor (deduplicated).
     *
     * @param array<int,int|null> $tagParent
     * @return array<int,int>
     */
    private function tagsForNode(int $nodeId, array $tagParent): array
    {
        if ($nodeId > 0 && array_key_exists($nodeId, $tagParent)) {
            $tags = [$nodeId];
            $parent = $tagParent[$nodeId];
            if ($parent !== null) {
                $tags[] = $parent;
            }
            return array_values(array_unique($tags));
        }

        // Flarum's default 'General' tag, if this forum still has it
        $fallback = (int) $this->state->getSetting('fallback_tag_id', '0');
        if ($fallback === 0 && $this->state->getMappedId('tag', 1) === null) {
            $fallback = 1;
        }
        $exists = array_key_exists($fallback, $tagParent);
        $this->state->addAudit('discussions', 'node_without_tag',
            'thread in a node without a tag (e.g. Page) -> ' . ($exists ? 'tag General' : 'no tag'), 1);
        return $exists ? [$fallback] : [];
    }

    /**
     * @param array<int,int> $userMap
     */
    private function mapUser(array $userMap, int $xfUserId): ?int
    {
        if ($xfUserId <= 0) {
            return null;
        }
        return $userMap[$xfUserId] ?? null;
    }
}
