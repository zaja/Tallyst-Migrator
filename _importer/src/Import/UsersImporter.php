<?php
/**
 * UsersImporter — users.jsonl -> Flarum users (+ group_user, + idmap 'user').
 *
 * Key decisions:
 *  - ID preservation: Flarum user.id = XF user_id, EXCEPT when reconciliation applies.
 *  - Reconciliation: if an existing Flarum user matches by email or username,
 *    the XF user is MAPPED onto it (no new row). Special case: XF superadmin
 *    (zaja) -> existing Flarum admin; the XF email + bcrypt + join date are taken over.
 *  - Username: sanitized into Flarum format, original goes into nickname.
 *  - Password: bcrypt passthrough; anything else (vBulletin/none) -> empty (reset required).
 *  - State: banned (flag OR XF group 52) -> suspended_until (far future).
 *  - Groups: membership is written only for non-implicit groups (not Guest/Member).
 *
 * Counters (discussion_count/comment_count) stay 0 — recalculation at the end.
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\Support\Username;

final class UsersImporter extends AbstractImporter
{
    private const BATCH = 500;
    private const BANNED_GROUP_XF = 52;
    private const SUSPEND_UNTIL = '2099-01-01 00:00:00';

    /** Flarum implicit groups — membership is NOT written. */
    private const IMPLICIT_FLARUM_GROUPS = [2, 3];

    public function name(): string
    {
        return 'users';
    }

    public function run(): void
    {
        $reader = $this->reader('users.jsonl');
        if (!$reader->exists()) {
            $this->log('users.jsonl does not exist — skipping.');
            return;
        }

        $groupMap = $this->state->getMap('group'); // xf_group_id => flarum_group_id
        if ($groupMap === []) {
            throw new \RuntimeException('No group mapping — run the "groups" phase before "users".');
        }

        // Preload existing Flarum users for reconciliation + uniqueness.
        // IMPORTANT: reconciliation goes EXCLUSIVELY by username. Email match is
        // deliberately excluded because the installation admin email may by chance
        // equal the email of some ordinary XF user (e.g. hanja) -> wrong merge.
        $byUsername = [];        // lower(username) => flarum_id
        $flarumEmailById = [];   // flarum_id => lower(email)
        $usedUsernames = [];     // lower(username) => true
        $usedEmails = [];        // lower(email) => true
        foreach ($this->db->table('users')->get(['id', 'username', 'email']) as $u) {
            $un = mb_strtolower((string) $u->username);
            $em = mb_strtolower((string) $u->email);
            $byUsername[$un] = (int) $u->id;
            $flarumEmailById[(int) $u->id] = $em;
            $usedUsernames[$un] = true;
            $usedEmails[$em] = true;
        }

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;
        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        $insertBuffer = [];
        $groupUserBuffer = [];
        $idPairs = [];
        $processed = $skip;
        $inserted = 0;
        $reconciled = 0;
        $line = $skip;

        foreach ($this->iterate($reader, $skip, $total) as [$line, $row]) {
            $xfId = (int) $row['user_id'];
            $origName = (string) ($row['username'] ?? '');
            $email = mb_strtolower(trim((string) ($row['email'] ?? '')));

            // --- Reconciliation: does it already exist (ONLY by username)? ---------
            $matchId = ($origName !== '' && isset($byUsername[mb_strtolower($origName)]))
                ? $byUsername[mb_strtolower($origName)]
                : null;

            if ($matchId !== null) {
                // Release the matched user's old email, reserve the new (XF) email,
                // so the remaining users do not duplicate it and this one can take it over.
                $oldEmail = $flarumEmailById[$matchId] ?? null;
                if ($oldEmail !== null && $oldEmail !== $email) {
                    unset($usedEmails[$oldEmail]);
                }
                if ($email !== '') {
                    $usedEmails[$email] = true;
                    $flarumEmailById[$matchId] = $email;
                }

                $this->reconcile($matchId, $row);
                $this->state->mapId('user', $xfId, $matchId);
                $this->applyMemberships($matchId, $row, $groupMap, $groupUserBuffer);
                $reconciled++;
                $processed++;
                continue;
            }

            // --- New user (we keep the XF id) -----------------------------------
            $base = Username::sanitize($origName !== '' ? $origName : ('user' . $xfId));
            $username = Username::unique($base, $usedUsernames, $xfId);

            $email = $this->uniqueEmail($email, $xfId, $usedEmails);

            $pw = $this->password($row['password'] ?? null);
            if ($pw === '') {
                $this->state->addAudit('users', 'password_reset_required',
                    'XF password is not bcrypt (vBulletin/none) -> empty, user must reset', 1);
            }

            $confirmed = $this->isConfirmed((string) ($row['user_state'] ?? ''));
            $banned = $this->isBanned($row, $groupMap);

            $insertBuffer[] = [
                'id' => $xfId,
                'username' => $username,
                'nickname' => mb_substr($origName, 0, 100) ?: null,
                'email' => $email,
                'is_email_confirmed' => $confirmed ? 1 : 0,
                'password' => $pw,
                'joined_at' => $this->dt((int) ($row['register_date'] ?? 0)),
                'last_seen_at' => $this->dt((int) ($row['last_activity'] ?? 0)),
                'discussion_count' => 0,
                'comment_count' => 0,
                'suspended_until' => $banned ? self::SUSPEND_UNTIL : null,
                'suspend_reason' => $banned ? 'Migrated from XenForo (ban)' : null,
            ];
            $idPairs[$xfId] = $xfId;
            $this->applyMemberships($xfId, $row, $groupMap, $groupUserBuffer);
            $inserted++;
            $processed++;

            if (count($insertBuffer) >= self::BATCH) {
                $this->flush($insertBuffer, $groupUserBuffer, $idPairs, $processed, $line);
            }
        }

        $this->flush($insertBuffer, $groupUserBuffer, $idPairs, $processed, $line);

        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $processed processed ($inserted new, $reconciled reconciled).");
    }

    /**
     * @param array<int,array<string,mixed>> $insertBuffer
     * @param array<int,array<string,mixed>> $groupUserBuffer
     * @param array<int,int> $idPairs
     */
    private function flush(array &$insertBuffer, array &$groupUserBuffer, array &$idPairs, int $processed, int $line): void
    {
        if ($insertBuffer === [] && $groupUserBuffer === []) {
            return;
        }
        $this->db->transaction(function () use (&$insertBuffer, &$groupUserBuffer) {
            foreach (array_chunk($insertBuffer, 200) as $chunk) {
                $this->db->table('users')->insert($chunk);
            }
            foreach (array_chunk($groupUserBuffer, 500) as $chunk) {
                // insertOrIgnore: avoid duplicate membership (composite PK user_id+group_id).
                $this->db->table('group_user')->insertOrIgnore($chunk);
            }
        });

        $this->state->mapIdBatch('user', $idPairs);
        $this->state->updateTask($this->name(), 'running', $processed, $line);

        $insertBuffer = [];
        $groupUserBuffer = [];
        $idPairs = [];
    }

    /**
     * Reconciliation of an existing user: take over the XF email + password + join date
     * + nickname + email confirmation. (User's decision for the superadmin.)
     *
     * @param array<string,mixed> $row
     */
    private function reconcile(int $flarumId, array $row): void
    {
        $update = [
            'nickname' => mb_substr((string) ($row['username'] ?? ''), 0, 100) ?: null,
        ];

        $email = mb_strtolower(trim((string) ($row['email'] ?? '')));
        if ($email !== '') {
            $update['email'] = $email;
            $update['is_email_confirmed'] = $this->isConfirmed((string) ($row['user_state'] ?? '')) ? 1 : 0;
        }

        $pw = $this->password($row['password'] ?? null);
        if ($pw !== '') {
            $update['password'] = $pw;
        }

        $joined = $this->dt((int) ($row['register_date'] ?? 0));
        if ($joined !== null) {
            $update['joined_at'] = $joined;
        }

        $this->db->table('users')->where('id', $flarumId)->update($update);
        $this->state->addAudit('users', 'reconciled',
            'XF user merged with an existing Flarum user (email/username match)', 1);
    }

    /**
     * Write memberships into group_user for the primary + secondary groups (except implicit ones).
     *
     * @param array<string,mixed> $row
     * @param array<int,int> $groupMap
     * @param array<int,array<string,mixed>> $groupUserBuffer
     */
    private function applyMemberships(int $flarumUserId, array $row, array $groupMap, array &$groupUserBuffer): void
    {
        $xfGroups = [];
        $primary = (int) ($row['user_group_id'] ?? 0);
        if ($primary > 0) {
            $xfGroups[] = $primary;
        }
        foreach ((array) ($row['secondary_group_ids'] ?? []) as $g) {
            $xfGroups[] = (int) $g;
        }

        $joinedAt = $this->dt((int) ($row['register_date'] ?? 0)) ?? date('Y-m-d H:i:s');
        $seen = [];
        foreach (array_unique($xfGroups) as $xfG) {
            if ($xfG === self::BANNED_GROUP_XF) {
                continue; // ban -> suspension, not membership
            }
            $flG = $groupMap[$xfG] ?? null;
            if ($flG === null || in_array($flG, self::IMPLICIT_FLARUM_GROUPS, true)) {
                continue;
            }
            if (isset($seen[$flG])) {
                continue;
            }
            $seen[$flG] = true;
            $groupUserBuffer[] = [
                'user_id' => $flarumUserId,
                'group_id' => $flG,
                'created_at' => $joinedAt,
            ];
        }
    }

    /** XF password block -> Flarum password hash (bcrypt) or '' (reset required). */
    private function password($pw): string
    {
        if (!is_array($pw)) {
            return '';
        }
        $type = (string) ($pw['hash_type'] ?? '');
        $hash = (string) ($pw['password_hash'] ?? '');
        if ($type === 'bcrypt' && $hash !== '' && str_starts_with($hash, '$2')) {
            return $hash;
        }
        return '';
    }

    private function isConfirmed(string $state): bool
    {
        // valid and email_bounce were previously confirmed; anything else was not.
        return in_array($state, ['valid', 'email_bounce'], true);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,int> $groupMap
     */
    private function isBanned(array $row, array $groupMap): bool
    {
        if (!empty($row['is_banned'])) {
            return true;
        }
        $groups = [(int) ($row['user_group_id'] ?? 0)];
        foreach ((array) ($row['secondary_group_ids'] ?? []) as $g) {
            $groups[] = (int) $g;
        }
        return in_array(self::BANNED_GROUP_XF, $groups, true);
    }

    /**
     * Ensure a unique email; on collision add +xfid to the local part. Audit.
     *
     * @param array<string,bool> $used
     */
    private function uniqueEmail(string $email, int $xfId, array &$used): string
    {
        if ($email === '') {
            $email = 'user' . $xfId . '@migrated.invalid';
            $this->state->addAudit('users', 'email_missing', 'XF user without email -> placeholder', 1);
        }
        if (!isset($used[$email])) {
            $used[$email] = true;
            return $email;
        }

        // Collision: insert +xfid before @.
        $at = strpos($email, '@');
        if ($at !== false) {
            $local = substr($email, 0, $at);
            $domain = substr($email, $at);
            $candidate = $local . '+xf' . $xfId . $domain;
        } else {
            $candidate = 'user' . $xfId . '@migrated.invalid';
        }
        $candidate = mb_strtolower($candidate);
        $used[$candidate] = true;
        $this->state->addAudit('users', 'email_collision',
            'duplicate email -> added +xf{id} for uniqueness', 1);
        return $candidate;
    }
}
