<?php
/**
 * Environment — checks the runtime environment before export.
 *
 * Returns a structured report: PHP version, extensions, writability of the
 * working directories, and the critical security check of whether the data dir
 * is outside the web root.
 */

declare(strict_types=1);

namespace XFFM;

final class Environment
{
    /** Minimum supported PHP version. */
    private const MIN_PHP = '7.4.0';

    /** Required PHP extensions. */
    private const REQUIRED_EXT = ['pdo_mysql', 'pdo_sqlite', 'json', 'mbstring', 'zip'];

    /**
     * @return array{
     *   ok: bool,
     *   checks: array<int,array{name:string,ok:bool,detail:string,critical:bool}>
     * }
     */
    public function check(): array
    {
        $checks = [];

        // PHP version
        $phpOk = version_compare(PHP_VERSION, self::MIN_PHP, '>=');
        $checks[] = $this->row('PHP version', $phpOk, PHP_VERSION . ' (min ' . self::MIN_PHP . ')', true);

        // Extensions
        foreach (self::REQUIRED_EXT as $ext) {
            $loaded = extension_loaded($ext);
            $checks[] = $this->row('Extension: ' . $ext, $loaded, $loaded ? 'loaded' : 'MISSING', true);
        }

        // Working directories writable
        foreach (['state' => XFFM_STATE_DIR, 'export' => XFFM_EXPORT_DIR, 'logs' => XFFM_LOG_DIR, 'tmp' => XFFM_TMP_DIR] as $label => $dir) {
            $w = is_dir($dir) && is_writable($dir);
            $checks[] = $this->row('Writable dir: ' . $label, $w, $dir, true);
        }

        // SECURITY: data outside the web root
        $outside = defined('XFFM_DATA_OUTSIDE_WEBROOT') && XFFM_DATA_OUTSIDE_WEBROOT;
        $checks[] = $this->row(
            'Data outside web root',
            $outside,
            $outside
                ? XFFM_DATA_DIR . ' (safe)'
                : 'WARNING: data is inside the web root (' . XFFM_DATA_DIR . ') — sensitive files may be accessible!',
            true
        );

        // XF config readable
        $cfg = is_file(XFFM_XF_CONFIG) && is_readable(XFFM_XF_CONFIG);
        $checks[] = $this->row('XenForo config readable', $cfg, XFFM_XF_CONFIG, true);

        // Memory limit (informational)
        $checks[] = $this->row('memory_limit', true, (string) ini_get('memory_limit'), false);
        $checks[] = $this->row('max_execution_time', true, (string) ini_get('max_execution_time'), false);

        $ok = true;
        foreach ($checks as $c) {
            if ($c['critical'] && !$c['ok']) {
                $ok = false;
            }
        }

        return ['ok' => $ok, 'checks' => $checks];
    }

    /**
     * @return array{name:string,ok:bool,detail:string,critical:bool}
     */
    private function row(string $name, bool $ok, string $detail, bool $critical): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $detail, 'critical' => $critical];
    }
}
