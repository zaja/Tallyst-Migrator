<?php
/**
 * AvatarPaths — single source of truth for avatar paths.
 *
 * Used by AvatarsExporter (manifest) and AvatarFilesStager (staging).
 *
 *   source : data/avatars/{size}/{floor(user_id/1000)}/{user_id}.jpg
 *   staged : avatars/{user_id}.jpg   (relative to the bundle root; a single size)
 *
 * Only the LARGEST available size (PRIMARY_PREFERENCE) is staged — on import
 * Flarum regenerates the other dimensions from the original.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class AvatarPaths
{
    /** XF avatar sizes on disk. */
    public const SIZES = ['s', 'm', 'l', 'o', 'h'];

    /** Selection order for the primary one (highest quality/largest first). */
    public const PRIMARY_PREFERENCE = ['o', 'h', 'l', 'm', 's'];

    /** XF2 avatar path for the given size (relative to the XF root). */
    public static function source(string $size, int $userId): string
    {
        $bucket = (int) floor($userId / 1000);
        return "data/avatars/{$size}/{$bucket}/{$userId}.jpg";
    }

    /** Path in the bundle layout (relative to the files/ root). */
    public static function staged(int $userId): string
    {
        return "avatars/{$userId}.jpg";
    }
}
