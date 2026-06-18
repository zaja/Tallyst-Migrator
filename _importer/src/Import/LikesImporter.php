<?php
/**
 * LikesImporter — reactions.jsonl -> Flarum core likes (post_likes).
 *
 * User decision: reactions are imported into NATIVE Flarum likes, and ONLY positive ones
 * (is_positive=true in reaction_types.jsonl; XF types Like/Volim/Haha). Negative ones
 * (Wow/Tuzno/Ljuti) and anything not on a post (PM messages, profile posts) are
 * skipped + audit.
 *
 * Mapping:
 *  - post_id: posts are ID-preserved (Flarum post.id == XF post_id), so
 *    we use content_id directly. Reactions on non-imported (orphan) posts
 *    are dropped by INSERT IGNORE via the FK (post_likes.post_id -> posts.id).
 *  - user_id: via the 'user' idmap (reconciliation may change the id).
 *  - created_at: reaction_date (post_likes.created_at is NOT NULL).
 *
 * Dedup: the post_likes PK is (post_id, user_id); multiple positive reactions by the same
 * user on the same post -> a single like (insertOrIgnore). Run AFTER 'posts'.
 */

declare(strict_types=1);

namespace XFIM\Import;

final class LikesImporter extends AbstractImporter
{
    private const BATCH = 1000;

    /** @var array<int,int> xf_user_id => flarum_user_id */
    private array $userMap = [];
    /** @var array<int,bool> positive reaction_id => true */
    private array $positive = [];

    private int $auNonPost = 0;
    private int $auNonPositive = 0;
    private int $auUserUnmapped = 0;

    public function name(): string
    {
        return 'likes';
    }

    public function run(): void
    {
        $reader = $this->reader('reactions.jsonl');
        if (!$reader->exists()) {
            $this->log('reactions.jsonl does not exist — skipping.');
            return;
        }

        if (!$this->db->getSchemaBuilder()->hasTable('post_likes')) {
            throw new \RuntimeException('Table post_likes does not exist — is the flarum/likes extension enabled?');
        }

        $this->userMap = $this->state->getMap('user');
        if ($this->userMap === []) {
            throw new \RuntimeException('No user mapping — run "users" before "likes".');
        }

        $this->loadPositiveTypes();
        $this->log('Positive reaction types: ' . implode(',', array_keys($this->positive)));

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;
        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        $buffer = [];
        $processed = $skip;
        $imported = 0;
        $line = $skip;

        foreach ($this->iterate($reader, $skip, $total) as [$line, $row]) {
            $processed++;

            // Only reactions on posts.
            if ((string) ($row['content_type'] ?? '') !== 'post') {
                $this->auNonPost++;
                continue;
            }
            // Only positive ones.
            if (!isset($this->positive[(int) ($row['reaction_id'] ?? 0)])) {
                $this->auNonPositive++;
                continue;
            }
            // User via the idmap.
            $flarumUser = $this->userMap[(int) ($row['user_id'] ?? 0)] ?? null;
            if ($flarumUser === null) {
                $this->auUserUnmapped++;
                continue;
            }

            $buffer[] = [
                'post_id' => (int) $row['content_id'],
                'user_id' => $flarumUser,
                'created_at' => $this->dt((int) ($row['reaction_date'] ?? 0)) ?? date('Y-m-d H:i:s'),
            ];
            $imported++;

            if (count($buffer) >= self::BATCH) {
                $this->flush($buffer, $processed, $line);
            }
        }

        $this->flush($buffer, $processed, $line);
        $this->writeAudits();
        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $imported likes (attempted), "
            . "$this->auNonPositive negative, $this->auNonPost non-post, "
            . "$this->auUserUnmapped unmapped users (of $total).");
        $this->log('Note: likes on non-imported (orphan) posts are silently dropped via the FK.');
    }

    /**
     * @param array<int,array{post_id:int,user_id:int,created_at:string}> $buffer
     */
    private function flush(array &$buffer, int $processed, int $line): void
    {
        if ($buffer === []) {
            return;
        }
        $this->db->transaction(function () use (&$buffer) {
            foreach (array_chunk($buffer, 500) as $chunk) {
                // insertOrIgnore: dedup by PK (post_id,user_id) + silently skip
                // rows that would violate the FK (non-imported post / user).
                $this->db->table('post_likes')->insertOrIgnore($chunk);
            }
        });
        $this->state->updateTask($this->name(), 'running', $processed, $line);
        $buffer = [];
    }

    /** Load the positive reaction types from reaction_types.jsonl (is_positive=true). */
    private function loadPositiveTypes(): void
    {
        $reader = $this->reader('reaction_types.jsonl');
        if (!$reader->exists()) {
            throw new \RuntimeException('reaction_types.jsonl does not exist — cannot determine positive reactions.');
        }
        foreach ($reader->each() as [, $row]) {
            if (!empty($row['is_positive'])) {
                $this->positive[(int) $row['reaction_id']] = true;
            }
        }
        if ($this->positive === []) {
            throw new \RuntimeException('No positive reaction type in reaction_types.jsonl.');
        }
    }

    private function writeAudits(): void
    {
        if ($this->auNonPositive > 0) {
            $this->state->addAudit('likes', 'non_positive',
                'negative/neutral reaction (Wow/Tuzno/Ljuti) -> not a like', $this->auNonPositive);
        }
        if ($this->auNonPost > 0) {
            $this->state->addAudit('likes', 'non_post',
                'reaction on a PM/profile post -> skipped (Flarum likes are only on posts)', $this->auNonPost);
        }
        if ($this->auUserUnmapped > 0) {
            $this->state->addAudit('likes', 'user_unmapped',
                'reaction by an unmapped user -> skipped', $this->auUserUnmapped);
        }
    }
}
