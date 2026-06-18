<?php
/**
 * AttachmentPaths — single source of truth for attachment paths.
 *
 * Used by AttachmentsExporter (manifest) and AttachmentFilesStager (staging),
 * so that the source XF path, the normalized name and the staged path NEVER diverge.
 *
 *   source : internal_data/attachments/{floor(data_id/1000)}/{data_id}-{file_hash}.data
 *   staged : attachments/{floor(data_id/1000)}/{target_filename}   (relative to the bundle root)
 */

declare(strict_types=1);

namespace XFFM\Export;

final class AttachmentPaths
{
    /** XF2 original path (relative to the XF root). */
    public static function source(int $dataId, string $fileHash): string
    {
        $bucket = self::bucket($dataId);
        return "internal_data/attachments/{$bucket}/{$dataId}-{$fileHash}.data";
    }

    /**
     * Collision-safe name: {data_id}-{cleaned original}. Preserves the extension for MIME.
     */
    public static function targetFilename(int $dataId, string $filename): string
    {
        $base = $filename !== '' ? $filename : ('file_' . $dataId);
        $base = preg_replace('/[^\w.\- ]+/u', '_', $base) ?? $base;
        $base = trim((string) $base);
        if ($base === '') {
            $base = 'file_' . $dataId;
        }
        return $dataId . '-' . $base;
    }

    /** Path in the bundle layout (relative to the files/ root). */
    public static function staged(int $dataId, string $filename): string
    {
        return 'attachments/' . self::bucket($dataId) . '/' . self::targetFilename($dataId, $filename);
    }

    private static function bucket(int $dataId): int
    {
        return (int) floor($dataId / 1000);
    }
}
