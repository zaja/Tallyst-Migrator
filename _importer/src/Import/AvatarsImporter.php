<?php
/**
 * AvatarsImporter — files_avatars.jsonl -> Flarum avatar store + users.avatar_url.
 *
 * The exporter stages the original avatars into `files/avatars/{user_id}.{ext}` (bundle),
 * and the join user_id -> staged_path is in `files_avatars.jsonl`. This phase:
 *  1. for each record resolves the Flarum user id via idmap (type 'user'),
 *  2. copies the original from XFIM_BLOB_DIR/files/{staged_path} into the Flarum avatar store
 *     (public/assets/avatars/{name}.{ext}),
 *  3. sets users.avatar_url = {name}.{ext}.
 * Flarum itself regenerates smaller sizes from the original on first serving.
 *
 * MUST run AFTER 'users' (needs idmap 'user'). Resume via the cursor
 * (number of processed lines in files_avatars.jsonl).
 */

declare(strict_types=1);

namespace XFIM\Import;

use Flarum\Foundation\Paths;
use XFIM\FlarumApp;
use XFIM\Support\Uuid;

final class AvatarsImporter extends AbstractImporter
{
    private const BATCH = 500;

    private const ALLOWED_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    private string $filesRoot;
    private string $avatarDir;

    public function name(): string
    {
        return 'avatars';
    }

    public function run(): void
    {
        $reader = $this->reader('files_avatars.jsonl');
        if (!$reader->exists()) {
            $this->log('files_avatars.jsonl does not exist — skipping.');
            return;
        }

        $userMap = $this->state->getMap('user'); // xf_user_id => flarum_user_id
        if ($userMap === []) {
            throw new \RuntimeException('No user mapping — run the "users" phase before "avatars".');
        }

        $this->filesRoot = XFIM_BLOB_DIR . '/files';
        if (!is_dir($this->filesRoot)) {
            throw new \RuntimeException('files/ bundle does not exist in the blob: ' . $this->filesRoot
                . ' (was the export extracted into XFIM_BLOB_DIR?).');
        }

        $paths = FlarumApp::boot()->make(Paths::class);
        $this->avatarDir = $paths->public . '/assets/avatars';
        if (!is_dir($this->avatarDir) && !@mkdir($this->avatarDir, 0755, true) && !is_dir($this->avatarDir)) {
            throw new \RuntimeException('Cannot create avatar store: ' . $this->avatarDir);
        }

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;
        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        $updates = [];   // [flarum_id => avatar_url]
        $processed = $skip;
        $imported = 0;
        $missing = 0;
        $unmapped = 0;
        $line = $skip;

        foreach ($this->iterate($reader, $skip, $total) as [$line, $row]) {
            $xfUserId = (int) ($row['user_id'] ?? 0);
            $stagedPath = (string) ($row['staged_path'] ?? $row['path'] ?? $row['rel_path'] ?? '');

            $flarumId = $userMap[$xfUserId] ?? null;
            if ($flarumId === null) {
                $this->state->addAudit('avatars', 'user_unmapped',
                    'avatar for a non-existent/unmapped user -> skipped', 1);
                $unmapped++;
                $processed++;
                continue;
            }

            $src = $stagedPath !== ''
                ? $this->filesRoot . '/' . ltrim($stagedPath, '/')
                : '';
            if ($src === '' || !is_file($src)) {
                $this->state->addAudit('avatars', 'file_missing',
                    'original avatar not found in the files/ bundle -> skipped', 1);
                $missing++;
                $processed++;
                continue;
            }

            $ext = strtolower(pathinfo($stagedPath, PATHINFO_EXTENSION));
            if (!in_array($ext, self::ALLOWED_EXT, true)) {
                $ext = 'jpg';
            }
            $name = str_replace('-', '', Uuid::v4()) . '.' . $ext;
            $dest = $this->avatarDir . '/' . $name;

            if (!@copy($src, $dest)) {
                $this->state->addAudit('avatars', 'copy_failed',
                    'copying the avatar failed -> skipped', 1);
                $missing++;
                $processed++;
                continue;
            }

            $updates[$flarumId] = $name;
            $imported++;
            $processed++;

            if (count($updates) >= self::BATCH) {
                $this->flush($updates, $processed, $line);
            }
        }

        $this->flush($updates, $processed, $line);
        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $imported avatars set, $missing missing, $unmapped unmapped (of $total).");
    }

    /**
     * Write avatar_url per user (values differ -> individual update
     * within a single transaction).
     *
     * @param array<int,string> $updates flarum_id => avatar_url
     */
    private function flush(array &$updates, int $processed, int $line): void
    {
        if ($updates === []) {
            return;
        }
        $this->db->transaction(function () use ($updates) {
            foreach ($updates as $flarumId => $avatarUrl) {
                $this->db->table('users')->where('id', $flarumId)->update(['avatar_url' => $avatarUrl]);
            }
        });
        $this->state->updateTask($this->name(), 'running', $processed, $line);
        $updates = [];
    }
}
