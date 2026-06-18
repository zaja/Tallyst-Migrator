<?php
/**
 * AvatarFilesStager — stages avatars into the bundle: avatars/{user_id}.jpg.
 *
 * Stages ONLY the largest available size (o > h > l > m > s) because on import
 * Flarum regenerates the other dimensions from the original. Hardlink, idempotent.
 * The output files_avatars.jsonl is a receipt of the staged files.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class AvatarFilesStager extends AbstractFilesStager
{
    public function taskName(): string
    {
        return 'stage_avatars';
    }

    public function outputFilename(): string
    {
        return 'files_avatars.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('user');
    }

    protected function auditChannel(): string
    {
        return 'stage_avatars';
    }

    protected function baseSelect(): string
    {
        $u = $this->db->quoteIdent($this->db->table('user'));
        return 'SELECT user_id, avatar_date FROM ' . $u;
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
        if ((int) ($row['avatar_date'] ?? 0) <= 0) {
            return null; // no uploaded avatar
        }

        $userId = (int) $row['user_id'];

        // Pick the largest available size on disk.
        $srcRel = null;
        $size = null;
        foreach (AvatarPaths::PRIMARY_PREFERENCE as $s) {
            $rel = AvatarPaths::source($s, $userId);
            if (is_file(XFFM_XF_ROOT . '/' . $rel)) {
                $srcRel = $rel;
                $size = $s;
                break;
            }
        }

        if ($srcRel === null) {
            $this->bump('_missing', 'avatar_date>0 but no size exists on disk -> skipped');
            return null;
        }

        $stagedRel = AvatarPaths::staged($userId);
        $res = $this->stageFile($srcRel, $stagedRel);
        $this->record($res['method'], $res['bytes']);
        if (!$res['ok']) {
            return null;
        }

        return [
            'user_id' => $userId,
            'staged_path' => $stagedRel,
            'bytes' => $res['bytes'],
            'method' => $res['method'],
            'source_size' => $size,
        ];
    }
}
