<?php
/**
 * AttachmentFilesStager — stages attachments into the bundle: attachments/{bucket}/{name}.
 *
 * Reads the same rows as AttachmentsExporter (via AttachmentPaths, without drift),
 * then hardlinks every existing file into the normalized layout.
 * The output files_attachments.jsonl is a receipt of the staged files.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class AttachmentFilesStager extends AbstractFilesStager
{
    public function taskName(): string
    {
        return 'stage_attachments';
    }

    public function outputFilename(): string
    {
        return 'files_attachments.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('attachment');
    }

    protected function auditChannel(): string
    {
        return 'stage_attachments';
    }

    protected function baseSelect(): string
    {
        $a = $this->db->quoteIdent($this->db->table('attachment'));
        $d = $this->db->quoteIdent($this->db->table('attachment_data'));
        return 'SELECT a.attachment_id, a.data_id, d.filename, d.file_hash'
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

        // Orphan (no data row) — nothing to stage; AttachmentsExporter already audits this.
        if ($dataId === 0 || $fileHash === '') {
            $this->bump('_orphan', 'attachment without an attachment_data row -> nothing to stage');
            return null;
        }

        $srcRel = AttachmentPaths::source($dataId, $fileHash);
        $stagedRel = AttachmentPaths::staged($dataId, $filename);
        $res = $this->stageFile($srcRel, $stagedRel);
        $this->record($res['method'], $res['bytes']);
        if (!$res['ok']) {
            return null;
        }

        return [
            'attachment_id' => (int) $row['attachment_id'],
            'data_id' => $dataId,
            'staged_path' => $stagedRel,
            'bytes' => $res['bytes'],
            'method' => $res['method'],
        ];
    }
}
