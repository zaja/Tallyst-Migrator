<?php
/**
 * AttachmentsImporter — attachments.jsonl -> fof/upload (fof_upload_files) +
 * physical transfer of files into public/assets/files + attachmap (for posts/dialogs).
 *
 * Flarum-native approach (without inventing folders): files are copied into
 * public/assets/files/migrated/{bucket}/{attachment_id}-{name} (like any
 * native upload), a row is created in fof_upload_files (uuid, url, type, size...),
 * and embedding into the post content is handled by the posts phase via fof BBCode
 * ([upl-image-preview ...] / [upl-text-preview ...]).
 *
 * Source of the originals (NEW FORMAT): the exporter delivers all attachments in the
 * `files/` bundle inside the blob, and the mapping attachment_id -> staged_path is in
 * `files_attachments.jsonl`. The source file = XFIM_BLOB_DIR/files/{staged_path}
 * (e.g. files/attachments/0/1-photo.jpg). There is no longer any dependency on the raw
 * XF tree (internal_data/attachments) nor the XFIM_ATTACH_SRC env variable.
 *
 * MUST run BEFORE 'posts' (posts embed uuid/url). fof links files to posts by
 * scanning the content, so there is no FK/circular dependency.
 */

declare(strict_types=1);

namespace XFIM\Import;

use Flarum\Foundation\Paths;
use XFIM\FlarumApp;
use XFIM\Support\Uuid;

final class AttachmentsImporter extends AbstractImporter
{
    private const BATCH = 500;

    private const EXT_MIME = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
        'svg' => 'image/svg+xml', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        'pdf' => 'application/pdf', 'zip' => 'application/zip', 'rar' => 'application/vnd.rar',
        'txt' => 'text/plain', 'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel',
    ];

    private string $filesRoot;
    private string $publicFilesDir;
    private string $baseUrl;
    /** @var array<int,string> attachment_id => staged_path (relative to files/) */
    private array $staged = [];
    /** @var \finfo|null */
    private $finfo = null;

    public function name(): string
    {
        return 'attachments';
    }

    public function run(): void
    {
        $reader = $this->reader('attachments.jsonl');
        if (!$reader->exists()) {
            $this->log('attachments.jsonl does not exist — skipping.');
            return;
        }
        if (!$this->db->getSchemaBuilder()->hasTable('fof_upload_files')) {
            $this->log('fof/upload is not enabled — skipping.');
            return;
        }

        // The attachment source is the `files/` bundle inside the blob (not the raw XF tree).
        $this->filesRoot = XFIM_BLOB_DIR . '/files';
        if (!is_dir($this->filesRoot)) {
            throw new \RuntimeException('files/ bundle does not exist in the blob: ' . $this->filesRoot
                . ' (was the export unpacked into XFIM_BLOB_DIR?).');
        }

        $paths = FlarumApp::boot()->make(Paths::class);
        $this->publicFilesDir = $paths->public . '/assets/files';
        if (!is_dir($this->publicFilesDir) && !@mkdir($this->publicFilesDir, 0755, true) && !is_dir($this->publicFilesDir)) {
            throw new \RuntimeException('Cannot create: ' . $this->publicFilesDir);
        }

        $config = require XFIM_XF_ROOT . '/config.php';
        $this->baseUrl = rtrim((string) ($config['url'] ?? ''), '/');

        if (function_exists('finfo_open')) {
            $this->finfo = new \finfo(FILEINFO_MIME_TYPE);
        }

        $this->log('Loading files_attachments.jsonl (attachment_id -> staged_path)...');
        $this->loadStagedMap();
        $this->log('Attachment map: ' . count($this->staged) . ' records.');

        $userMap = $this->state->getMap('user');

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;
        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        $fofBuffer = [];
        $mapBuffer = [];
        $processed = $skip;
        $imported = 0;
        $missing = 0;
        $line = $skip;

        foreach ($this->iterate($reader, $skip, $total) as [$line, $row]) {
            $attachId = (int) $row['attachment_id'];
            $dataId = (int) $row['data_id'];

            // Source: files/{staged_path} from files_attachments.jsonl.
            $stagedPath = $this->staged[$attachId] ?? null;
            $src = $stagedPath !== null
                ? $this->filesRoot . '/' . ltrim($stagedPath, '/')
                : null;

            if ($src === null || !is_file($src)) {
                $this->state->addAudit('attachments', 'file_missing',
                    'source file not found in the files/ bundle -> skipped', 1);
                $missing++;
                $processed++;
                continue;
            }

            $baseName = (string) ($row['target_filename'] ?: ($dataId . '.dat'));
            $bucket = intdiv($dataId, 1000);
            $relPath = sprintf('migrated/%d/%d-%s', $bucket, $attachId, $baseName);
            $destAbs = $this->publicFilesDir . '/' . $relPath;

            $size = (int) ($row['file_size'] ?? 0);
            if (!is_file($destAbs) || filesize($destAbs) !== $size) {
                $destDir = dirname($destAbs);
                if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
                    throw new \RuntimeException('Cannot create directory: ' . $destDir);
                }
                if (!@copy($src, $destAbs)) {
                    $this->state->addAudit('attachments', 'copy_failed',
                        'file copy failed -> skipped', 1);
                    $missing++;
                    $processed++;
                    continue;
                }
            }

            $isImage = !empty($row['is_image']);
            $mime = $this->mimeFor($destAbs, $baseName);
            $uuid = Uuid::v4();
            $url = $this->baseUrl . '/assets/files/' . $relPath;

            $fofBuffer[] = [
                'actor_id' => $this->mapUser($userMap, (int) ($row['user_id'] ?? 0)),
                'base_name' => mb_substr($baseName, 0, 255),
                'path' => mb_substr($relPath, 0, 255),
                'url' => mb_substr($url, 0, 255),
                'type' => mb_substr($mime, 0, 255),
                'size' => $size,
                'upload_method' => 'local',
                'created_at' => $this->dt((int) ($row['upload_date'] ?? 0)) ?? date('Y-m-d H:i:s'),
                'uuid' => $uuid,
                'hidden' => 0,
                'shared' => 0,
                'image_width' => $isImage ? ((int) ($row['width'] ?? 0) ?: null) : null,
                'image_height' => $isImage ? ((int) ($row['height'] ?? 0) ?: null) : null,
            ];

            $mapBuffer[] = [
                'attach_id' => $attachId,
                'uuid' => $uuid,
                'url' => $url,
                'is_image' => $isImage ? 1 : 0,
                'name' => (string) ($row['filename'] ?? $baseName),
            ];

            $imported++;
            $processed++;

            if (count($fofBuffer) >= self::BATCH) {
                $this->flush($fofBuffer, $mapBuffer, $processed, $line);
            }
        }

        $this->flush($fofBuffer, $mapBuffer, $processed, $line);
        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $imported attachments imported, $missing skipped (of $total).");
    }

    /**
     * @param array<int,array<string,mixed>> $fofBuffer
     * @param array<int,array<string,mixed>> $mapBuffer
     */
    private function flush(array &$fofBuffer, array &$mapBuffer, int $processed, int $line): void
    {
        if ($fofBuffer === [] && $mapBuffer === []) {
            return;
        }
        $this->db->transaction(function () use (&$fofBuffer) {
            foreach (array_chunk($fofBuffer, 200) as $chunk) {
                $this->db->table('fof_upload_files')->insert($chunk);
            }
        });
        $this->state->mapAttachBatch($mapBuffer);
        $this->state->updateTask($this->name(), 'running', $processed, $line);
        $fofBuffer = [];
        $mapBuffer = [];
    }

    /**
     * Load files_attachments.jsonl into the map attachment_id => staged_path.
     * staged_path is relative to `files/` (e.g. "attachments/0/1-photo.jpg").
     */
    private function loadStagedMap(): void
    {
        $reader = $this->reader('files_attachments.jsonl');
        if (!$reader->exists()) {
            throw new \RuntimeException('files_attachments.jsonl does not exist in the blob: '
                . $reader->path() . ' (required for the attachment source).');
        }
        foreach ($reader->each() as [, $row]) {
            $id = (int) ($row['attachment_id'] ?? 0);
            // Tolerant of the field name: staged_path is the contract, but also accept path/rel_path.
            $path = (string) ($row['staged_path'] ?? $row['path'] ?? $row['rel_path'] ?? '');
            if ($id > 0 && $path !== '') {
                $this->staged[$id] = $path;
            }
        }
    }

    private function mimeFor(string $path, string $name): string
    {
        if ($this->finfo !== null) {
            $m = @$this->finfo->file($path);
            if (is_string($m) && $m !== '' && $m !== 'application/octet-stream') {
                return $m;
            }
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return self::EXT_MIME[$ext] ?? 'application/octet-stream';
    }

    /** @param array<int,int> $userMap */
    private function mapUser(array $userMap, int $xfUserId): ?int
    {
        if ($xfUserId <= 0) {
            return null;
        }
        return $userMap[$xfUserId] ?? null;
    }
}
