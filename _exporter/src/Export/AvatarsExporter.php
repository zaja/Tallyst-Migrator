<?php
/**
 * AvatarsExporter — exports a manifest of user avatars into avatars.jsonl.
 *
 * Manifest strategy (like AttachmentsExporter): we do NOT copy bytes. For every
 * user with an uploaded avatar (avatar_date > 0) we store pointers to disk by
 * size (s/m/l/o/h), an existence check (exists_on_disk) and the dimensions.
 * The physical transfer (rsync from data/avatars/) happens later.
 *
 * XF2 path: data/avatars/{size}/{floor(user_id/1000)}/{user_id}.jpg
 * (avatar_date is only a cache-buster in the URL, it does NOT enter the file path).
 *
 * Gravatar/default avatars have no local file — the gravatar address is a field in
 * users.jsonl; this exporter covers exclusively locally uploaded avatars.
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Database;
use XFFM\State;

final class AvatarsExporter extends AbstractExporter
{
    private State $state;

    /** Counter buffer for the audit (missing on disk). */
    private array $auditBuffer = [];

    private const AUDIT_CHANNEL = 'avatars';

    public function __construct(Database $db, State $state)
    {
        parent::__construct($db);
        $this->state = $state;
    }

    public function taskName(): string
    {
        return 'avatars';
    }

    public function outputFilename(): string
    {
        return 'avatars.jsonl';
    }

    public function total(): int
    {
        // We iterate over all users; transform() skips those without an avatar (return null).
        return $this->db->count('user');
    }

    protected function baseSelect(): string
    {
        $u = $this->db->quoteIdent($this->db->table('user'));
        return 'SELECT user_id, avatar_date, avatar_width, avatar_height, avatar_highdpi'
            . ' FROM ' . $u;
    }

    protected function keyExpression(): string
    {
        return 'user_id';
    }

    protected function keyColumn(): string
    {
        return 'user_id';
    }

    public function transform(array $row): ?array
    {
        $avatarDate = (int) ($row['avatar_date'] ?? 0);
        if ($avatarDate <= 0) {
            return null; // no locally uploaded avatar -> skip
        }

        $userId = (int) $row['user_id'];

        $sources = [];
        $anyExists = false;
        foreach (AvatarPaths::SIZES as $size) {
            $rel = AvatarPaths::source($size, $userId);
            $exists = is_file(XFFM_XF_ROOT . '/' . $rel);
            $anyExists = $anyExists || $exists;
            $sources[$size] = ['path' => $rel, 'exists_on_disk' => $exists];
        }

        if (!$anyExists) {
            $this->bump('_missing_on_disk', 'avatar_date>0 but no file exists on disk -> skipped on import');
        }

        // Primary source for import: the largest available size.
        $primary = null;
        foreach (AvatarPaths::PRIMARY_PREFERENCE as $size) {
            if ($sources[$size]['exists_on_disk']) {
                $primary = $sources[$size]['path'];
                break;
            }
        }

        return [
            'user_id' => $userId,
            'avatar_date' => $avatarDate,
            'width' => (int) ($row['avatar_width'] ?? 0),
            'height' => (int) ($row['avatar_height'] ?? 0),
            'highdpi' => (int) ($row['avatar_highdpi'] ?? 0) === 1,
            'sources' => $sources,
            'primary_path' => $primary,
            'exists_on_disk' => $anyExists,
            'target_filename' => $userId . '.jpg',
            // Path in the bundle layout (FilesStager places the primary size via hardlink).
            'staged_path' => AvatarPaths::staged($userId),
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
        $this->afterBatch();
    }

    private function bump(string $tag, string $reason): void
    {
        if (!isset($this->auditBuffer[$tag])) {
            $this->auditBuffer[$tag] = ['reason' => $reason, 'count' => 0];
        }
        $this->auditBuffer[$tag]['count']++;
    }
}
