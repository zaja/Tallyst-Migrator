<?php
/**
 * Support\Username — converts an arbitrary XF username into a valid Flarum username.
 *
 * Flarum rule: ^[a-z0-9_-]+$ (case-insensitive), min 3, max 30, unique.
 * XF usernames often contain spaces, dots, unicode. Strategy:
 *  - sanitize into the allowed set (transliteration + replacement of invalid chars),
 *  - keep the ORIGINAL as a Flarum nickname (flarum/nicknames) for display,
 *  - ensure uniqueness (suffix with the XF user_id, then a counter).
 */

declare(strict_types=1);

namespace XFIM\Support;

final class Username
{
    public static function sanitize(string $original): string
    {
        $s = $original;

        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($t !== false) {
                $s = $t;
            }
        }

        // Everything invalid -> '_'; collapse consecutive ones.
        $s = (string) preg_replace('/[^a-zA-Z0-9_-]+/', '_', $s);
        $s = (string) preg_replace('/_+/', '_', $s);
        $s = trim($s, '_-');

        if ($s === '') {
            $s = 'user';
        }
        if (strlen($s) > 30) {
            $s = substr($s, 0, 30);
            $s = rtrim($s, '_-');
        }
        if (strlen($s) < 3) {
            $s = str_pad($s, 3, '0');
        }

        return $s;
    }

    /**
     * Return a unique username and register it in $used (lowercase => true).
     *
     * @param array<string,bool> $used
     */
    public static function unique(string $base, array &$used, int $fallbackId): string
    {
        $candidate = $base;
        if (!isset($used[strtolower($candidate)])) {
            $used[strtolower($candidate)] = true;
            return $candidate;
        }

        // First attempt: suffix with the XF id (ids are unique).
        $suffix = '_' . $fallbackId;
        $maxBase = 30 - strlen($suffix);
        $candidate = rtrim(substr($base, 0, max(1, $maxBase)), '_-') . $suffix;

        $i = 1;
        while (isset($used[strtolower($candidate)])) {
            $suffix = '_' . $fallbackId . '_' . $i;
            $maxBase = 30 - strlen($suffix);
            $candidate = rtrim(substr($base, 0, max(1, $maxBase)), '_-') . $suffix;
            $i++;
        }

        $used[strtolower($candidate)] = true;
        return $candidate;
    }
}
