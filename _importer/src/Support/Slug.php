<?php
/**
 * Support\Slug — generates a URL-safe slug and ensures uniqueness.
 */

declare(strict_types=1);

namespace XFIM\Support;

final class Slug
{
    public static function make(string $text): string
    {
        $s = $text;
        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($t !== false) {
                $s = $t;
            }
        }
        $s = strtolower($s);
        $s = (string) preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = trim($s, '-');
        if ($s === '') {
            $s = 'tag';
        }
        return mb_substr($s, 0, 100);
    }

    /**
     * Return a unique slug and register it in $used (slug => true).
     *
     * @param array<string,bool> $used
     */
    public static function unique(string $base, array &$used, int $fallbackId): string
    {
        if (!isset($used[$base])) {
            $used[$base] = true;
            return $base;
        }
        $candidate = mb_substr($base, 0, 100 - strlen('-' . $fallbackId)) . '-' . $fallbackId;
        $i = 1;
        while (isset($used[$candidate])) {
            $candidate = mb_substr($base, 0, 100 - strlen('-' . $fallbackId . '-' . $i)) . '-' . $fallbackId . '-' . $i;
            $i++;
        }
        $used[$candidate] = true;
        return $candidate;
    }
}
