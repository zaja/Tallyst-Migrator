<?php
/**
 * RecountImporter — authoritative recount of denormalized counters.
 *
 * The importer writes with the raw query builder (without Eloquent events), so the counters
 * that Flarum would normally maintain through events remain incorrect. This phase recomputes
 * them with SQL, using the same semantics as the core/extension refresh* methods:
 *
 *  discussions: comment_count   = visible comments (type=comment, is_private=0, hidden_at IS NULL)
 *               participant_count = COUNT(DISTINCT user_id) over non-private comments (without the hidden filter)
 *               first/last_post_id + last_post_number/last_posted_at/last_posted_user_id
 *  users:       comment_count    = posts (type=comment, is_private=0)
 *               discussion_count = discussions (is_private=0)
 *  tags:        discussion_count = non-private, non-hidden discussions with the tag (conditional: flarum/tags)
 *               last_posted_*    = the most recent such discussion by last_posted_at
 *
 * We do NOT touch: likes (flarum/likes has no denormalized like_count — it counts via the
 * relation) and search (MySQL FULLTEXT is maintained automatically on insert).
 *
 * Idempotent: it computes from scratch, so resume = re-running. Run
 * LAST (after posts/dialogs/likes).
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\FlarumApp;

final class RecountImporter extends AbstractImporter
{
    public function name(): string
    {
        return 'recount';
    }

    public function run(): void
    {
        $prefix = $this->db->getTablePrefix();
        $schema = $this->db->getSchemaBuilder();
        $hasTags = $schema->hasTable('tags') && $schema->hasTable('discussion_tag');

        $steps = $hasTags ? 7 : 5;
        $this->state->ensureTask($this->name(), $steps);
        $this->state->updateTask($this->name(), 'running', 0, 0);
        $done = 0;

        $d = $prefix . 'discussions';
        $p = $prefix . 'posts';
        $u = $prefix . 'users';

        // --- Discussions ------------------------------------------------------
        $this->log('Discussions: comment_count...');
        $this->db->statement(
            "UPDATE $d d
             LEFT JOIN (
                SELECT discussion_id, COUNT(*) AS cnt
                FROM $p
                WHERE type = 'comment' AND is_private = 0 AND hidden_at IS NULL
                GROUP BY discussion_id
             ) c ON c.discussion_id = d.id
             SET d.comment_count = COALESCE(c.cnt, 0)"
        );
        $this->state->updateTask($this->name(), 'running', ++$done, $done);

        $this->log('Discussions: participant_count...');
        $this->db->statement(
            "UPDATE $d d
             LEFT JOIN (
                SELECT discussion_id, COUNT(DISTINCT user_id) AS pc
                FROM $p
                WHERE type = 'comment' AND is_private = 0
                GROUP BY discussion_id
             ) a ON a.discussion_id = d.id
             SET d.participant_count = COALESCE(a.pc, 0)"
        );
        $this->state->updateTask($this->name(), 'running', ++$done, $done);

        $this->log('Discussions: first/last post pointers...');
        $this->db->statement(
            "UPDATE $d d
             LEFT JOIN (
                SELECT discussion_id, MIN(id) AS fid, MAX(id) AS lid
                FROM $p
                WHERE type = 'comment' AND is_private = 0 AND hidden_at IS NULL
                GROUP BY discussion_id
             ) a ON a.discussion_id = d.id
             SET d.first_post_id = a.fid, d.last_post_id = a.lid"
        );
        $this->db->statement(
            "UPDATE $d d
             JOIN $p pp ON pp.id = d.last_post_id
             SET d.last_post_number = pp.number,
                 d.last_posted_at = pp.created_at,
                 d.last_posted_user_id = pp.user_id"
        );
        $this->state->updateTask($this->name(), 'running', ++$done, $done);

        // --- Users ------------------------------------------------------------
        $this->log('Users: comment_count...');
        $this->db->statement(
            "UPDATE $u u
             LEFT JOIN (
                SELECT user_id, COUNT(*) AS cnt
                FROM $p
                WHERE type = 'comment' AND is_private = 0
                GROUP BY user_id
             ) c ON c.user_id = u.id
             SET u.comment_count = COALESCE(c.cnt, 0)"
        );
        $this->state->updateTask($this->name(), 'running', ++$done, $done);

        $this->log('Users: discussion_count...');
        $this->db->statement(
            "UPDATE $u u
             LEFT JOIN (
                SELECT user_id, COUNT(*) AS cnt
                FROM $d
                WHERE is_private = 0
                GROUP BY user_id
             ) c ON c.user_id = u.id
             SET u.discussion_count = COALESCE(c.cnt, 0)"
        );
        $this->state->updateTask($this->name(), 'running', ++$done, $done);

        // --- Tags (conditional) -----------------------------------------------
        if ($hasTags) {
            $t = $prefix . 'tags';
            $dt = $prefix . 'discussion_tag';

            $this->log('Tags: discussion_count...');
            $this->db->statement(
                "UPDATE $t t
                 LEFT JOIN (
                    SELECT dt.tag_id, COUNT(*) AS cnt
                    FROM $dt dt
                    JOIN $d d ON d.id = dt.discussion_id
                    WHERE d.is_private = 0 AND d.hidden_at IS NULL
                    GROUP BY dt.tag_id
                 ) a ON a.tag_id = t.id
                 SET t.discussion_count = COALESCE(a.cnt, 0)"
            );
            $this->state->updateTask($this->name(), 'running', ++$done, $done);

            $this->log('Tags: last_posted_* (most recent discussion)...');
            // Per tag, find the discussion with MAX(last_posted_at) among the visible ones.
            $this->db->statement(
                "UPDATE $t t
                 LEFT JOIN (
                    SELECT x.tag_id, x.discussion_id, d.last_posted_at, d.last_posted_user_id
                    FROM (
                        SELECT dt.tag_id,
                               SUBSTRING_INDEX(
                                   GROUP_CONCAT(dt.discussion_id ORDER BY d.last_posted_at DESC), ',', 1
                               ) AS discussion_id
                        FROM $dt dt
                        JOIN $d d ON d.id = dt.discussion_id
                        WHERE d.is_private = 0 AND d.hidden_at IS NULL AND d.last_posted_at IS NOT NULL
                        GROUP BY dt.tag_id
                    ) x
                    JOIN $d d ON d.id = x.discussion_id
                 ) a ON a.tag_id = t.id
                 SET t.last_posted_discussion_id = a.discussion_id,
                     t.last_posted_at = a.last_posted_at,
                     t.last_posted_user_id = a.last_posted_user_id"
            );
            $this->state->updateTask($this->name(), 'running', ++$done, $done);
        }

        // --- Cache flush ------------------------------------------------------
        // Clear the Flarum cache (settings, permissions, compiled formatter) so that
        // the newly imported content/counters are consistent.
        try {
            FlarumApp::boot()->make('cache.store')->flush();
            $this->log('Flarum cache cleared.');
        } catch (\Throwable $e) {
            $this->log('Cache flush skipped (' . $e->getMessage() . ') — manually: php flarum cache:clear');
        }

        $this->state->updateTask($this->name(), 'done', $done, $steps);
        $this->log("Done: $done recount steps" . ($hasTags ? '' : ' (tags skipped — flarum/tags is not active)') . '.');
    }
}
