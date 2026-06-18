<?php
/**
 * AttachmentsExporter — exports attachment metadata into attachments.jsonl.
 *
 * Manifest strategy: we do NOT copy bytes (81k files). We store a pointer to
 * disk (source_path), an existence check (exists_on_disk) and a collision-safe
 * target_filename. The physical transfer (rsync) happens later.
 *
 * Link to text: [ATTACH]ID -> [[XF_ATTACH:ID]] where ID = attachment_id.
 * XF2 original path: internal_data/attachments/{floor(data_id/1000)}/{data_id}-{file_hash}.data
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Database;
use XFFM\State;

final class AttachmentsExporter extends AbstractExporter
{
    private State $state;

    /** Counter buffer for the audit (missing/aggregate statistics). */
    private array $auditBuffer = [];

    private const AUDIT_CHANNEL = 'attachments';

    public function __construct(Database $db, State $state)
    {
        parent::__construct($db);
        $this->state = $state;
    }

    public function taskName(): string
    {
        return 'attachments';
    }

    public function outputFilename(): string
    {
        return 'attachments.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('attachment');
    }

    protected function baseSelect(): string
    {
        $a = $this->db->quoteIdent($this->db->table('attachment'));
        $d = $this->db->quoteIdent($this->db->table('attachment_data'));
        return 'SELECT a.attachment_id, a.data_id, a.content_type, a.content_id, a.attach_date,'
            . ' d.user_id, d.filename, d.file_size, d.file_hash, d.width, d.height,'
            . ' d.upload_date'
            . ' FROM ' . $a . ' a'
            . ' LEFT JOIN ' . $d . ' d ON d.data_id = a.data_id';
    }

    protected function keyExpression(): string
    {
        return 'a.attachment_id';
    }

    protected function keyColumn(): string
    {
        return 'attachment_id';
    }

    public function transform(array $row): ?array
    {
        $dataId = (int) ($row['data_id'] ?? 0);
        $fileHash = (string) ($row['file_hash'] ?? '');
        $filename = (string) ($row['filename'] ?? '');

        // Orphan: attachment without a data row (data deleted) -> audit + skip.
        if ($dataId === 0 || $fileHash === '') {
            $this->bump('_orphan', 'attachment without an attachment_data row -> skipped');
            return null;
        }

        $relPath = AttachmentPaths::source($dataId, $fileHash);
        $absPath = XFFM_XF_ROOT . '/' . $relPath;
        $exists = is_file($absPath);
        if (!$exists) {
            $this->bump('_missing_on_disk', 'physical file does not exist on disk -> will be skipped on import');
        }

        $isImage = (int) ($row['width'] ?? 0) > 0 || $this->looksLikeImage($filename);

        return [
            'attachment_id' => (int) $row['attachment_id'],
            'data_id' => $dataId,
            'content_type' => (string) ($row['content_type'] ?? ''),
            'content_id' => (int) ($row['content_id'] ?? 0),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'filename' => $filename,
            'file_size' => (int) ($row['file_size'] ?? 0),
            'file_hash' => $fileHash,
            'width' => (int) ($row['width'] ?? 0),
            'height' => (int) ($row['height'] ?? 0),
            'is_image' => $isImage,
            'upload_date' => (int) ($row['upload_date'] ?? $row['attach_date'] ?? 0),
            'source_path' => $relPath,
            'exists_on_disk' => $exists,
            'target_filename' => AttachmentPaths::targetFilename($dataId, $filename),
            // Path in the bundle layout (FilesStager places it here via hardlink).
            'staged_path' => AttachmentPaths::staged($dataId, $filename),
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

    private function looksLikeImage(string $filename): bool
    {
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tiff', 'svg'], true);
    }

    private function bump(string $tag, string $reason): void
    {
        if (!isset($this->auditBuffer[$tag])) {
            $this->auditBuffer[$tag] = ['reason' => $reason, 'count' => 0];
        }
        $this->auditBuffer[$tag]['count']++;
    }
}
