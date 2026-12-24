<?php
/**
 * XenForo -> Flarum Migrator
 * bootstrap.php — shared bootstrap for all entry points (UI and CLI).
 *
 * PRINCIPLE: The exporter is STRICTLY READ-ONLY against the XenForo database.
 * All writes go exclusively to the _exporter/{state,export,logs} directories.
 *
 * Compatibility: PHP 7.4+ (tested on PHP 8.4).
 */

declare(strict_types=1);

if (defined('XFFM_BOOTSTRAPPED')) {
    return;
}
define('XFFM_BOOTSTRAPPED', true);

// --- Migrator version -------------------------------------------------------
define('XFFM_VERSION', '1.1.0');
define('XFFM_FORMAT_VERSION', 1); // version of the JSONL/blob format

// --- Paths ------------------------------------------------------------------
// _exporter/ directory
define('XFFM_DIR', __DIR__);
// Root of the XenForo installation (parent of _exporter/) = the site's web root on nginx
define('XFFM_XF_ROOT', dirname(__DIR__));
// XenForo config (we read it ONLY for DB credentials)
define('XFFM_XF_CONFIG', XFFM_XF_ROOT . '/src/config.php');

/*
 * SECURITY (Nginx): the web server serves raw files from the web root via
 * `try_files $uri`. That is why we keep all SENSITIVE working files (SQLite state,
 * JSONL, blobs, access token, logs) OUTSIDE the site's web root — in
 * /home/<user>/htdocs/exporter_data/ which the nginx vhost does not serve.
 * The code (PHP) stays in _exporter/ because it must run through the browser.
 */
$dataDirCandidate = dirname(XFFM_XF_ROOT) . '/exporter_data';

// Files created by root could not be used by the web console afterwards. Stop before
// creating any, unless the forum or an earlier export belongs to root anyway.
if (PHP_SAPI === 'cli' && function_exists('posix_geteuid') && posix_geteuid() === 0
    && fileowner(XFFM_XF_ROOT) !== 0 && (!is_dir($dataDirCandidate) || fileowner($dataDirCandidate) !== 0)) {
    $owner = posix_getpwuid((int) fileowner(XFFM_XF_ROOT));
    fwrite(STDERR, "Do not run the exporter as root: the web console could not use the files afterwards.\n"
        . "Nothing was changed. Run it as the owner of the forum:\n\n  sudo -u " . ($owner['name'] ?? '#' . fileowner(XFFM_XF_ROOT))
        . ' php ' . implode(' ', array_map('strval', $argv ?? [])) . "\n");
    exit(1);
}
if (!is_dir($dataDirCandidate)) {
    @mkdir($dataDirCandidate, 0750, true);
}
// Fallback only if the parent is not writable (in which case we warn in the UI).
if (!is_dir($dataDirCandidate) || !is_writable($dataDirCandidate)) {
    $dataDirCandidate = XFFM_DIR . '/_data';
    define('XFFM_DATA_OUTSIDE_WEBROOT', false);
} else {
    define('XFFM_DATA_OUTSIDE_WEBROOT', true);
}
define('XFFM_DATA_DIR', $dataDirCandidate);

// Migrator working directories (all writable, outside the XF tree and, where possible, the web root)
define('XFFM_STATE_DIR', XFFM_DATA_DIR . '/state');
define('XFFM_EXPORT_DIR', XFFM_DATA_DIR . '/export');
define('XFFM_LOG_DIR', XFFM_DATA_DIR . '/logs');
define('XFFM_TMP_DIR', XFFM_DATA_DIR . '/tmp');

// --- Run mode detection (CLI vs web) ---------------------------------------
define('XFFM_IS_CLI', PHP_SAPI === 'cli');

// --- Strict error handling --------------------------------------------------
error_reporting(E_ALL);
ini_set('display_errors', XFFM_IS_CLI ? '1' : '0');
ini_set('log_errors', '1');

// --- Simple PSR-4-ish autoloader for the XFFM\ namespace -------------------
spl_autoload_register(static function (string $class): void {
    $prefix = 'XFFM\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = XFFM_DIR . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

// --- Ensure working directories exist --------------------------------------
foreach ([XFFM_STATE_DIR, XFFM_EXPORT_DIR, XFFM_LOG_DIR, XFFM_TMP_DIR] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
}

// --- Global handler for uncaught exceptions (readable output) --------------
set_exception_handler(static function (\Throwable $e): void {
    $msg = '[XFFM FATAL] ' . get_class($e) . ': ' . $e->getMessage()
        . ' @ ' . $e->getFile() . ':' . $e->getLine();
    error_log($msg);
    if (XFFM_IS_CLI) {
        fwrite(STDERR, $msg . "\n");
        exit(1);
    }
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage(),
        'type' => get_class($e),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit(1);
});
