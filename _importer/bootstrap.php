<?php
/**
 * XenForo -> Flarum Migrator — PHASE 2 (Importer)
 * bootstrap.php — shared bootstrap for all entry points (CLI).
 *
 * Unlike the exporter (READ-ONLY against the XF database), the importer WRITES to
 * the Flarum database. Access to the Flarum environment (DB, TextFormatter, Settings)
 * is obtained by booting the Flarum container via site.php — see src/FlarumApp.php.
 *
 * State/logs are written to DATA_DIR (outside the web root); the input blob is read
 * from BLOB_DIR (the extracted export). Nothing is written to the XF/Flarum code.
 *
 * Compatibility: PHP 8.1+ (Flarum v2 requirement).
 */

declare(strict_types=1);

if (defined('XFIM_BOOTSTRAPPED')) {
    return;
}
define('XFIM_BOOTSTRAPPED', true);

// --- Version --------------------------------------------------------------
define('XFIM_VERSION', '1.0.2');
define('XFIM_FORMAT_VERSION', 1); // must match the exporter format_version

// --- Paths ----------------------------------------------------------------
// _importer/ directory
define('XFIM_DIR', __DIR__);
// Root of the Flarum installation (parent of _importer/) = site web root
define('XFIM_XF_ROOT', dirname(__DIR__));

// SINGLE import root (drop zone + work space), OUTSIDE the web root.
// All other paths are derived from it. Override via env XFIM_HOME.
// Default: sibling of the Flarum web root (e.g. .../htdocs/flarum_import).
$home = getenv('XFIM_HOME') ?: (dirname(XFIM_XF_ROOT) . '/flarum_import');
define('XFIM_HOME', rtrim($home, '/'));

// Drop zone: the admin places the downloaded vol_*.tar + export_manifest.json HERE.
define('XFIM_INCOMING', XFIM_HOME . '/incoming');
// Input blob (extracted export: *.jsonl + files/ bundle).
// Override via env XFIM_BLOB_DIR (e.g. a separate work disk); default = HOME/blob.
define('XFIM_BLOB_DIR', getenv('XFIM_BLOB_DIR') ?: (XFIM_HOME . '/blob'));
// Work directory (state, logs) = HOME itself.
define('XFIM_DATA_DIR', XFIM_HOME);
define('XFIM_STATE_DIR', XFIM_HOME . '/state');
define('XFIM_LOG_DIR', XFIM_HOME . '/logs');

// Auto-create the structure (0750) if it does not exist.
foreach ([XFIM_HOME, XFIM_INCOMING, XFIM_BLOB_DIR, XFIM_STATE_DIR, XFIM_LOG_DIR] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
}
if (!is_dir(XFIM_STATE_DIR) || !is_writable(XFIM_STATE_DIR)) {
    fwrite(STDERR, '[XFIM FATAL] Import root is not writable: ' . XFIM_HOME
        . "\n  Set XFIM_HOME to a writable directory outside the web root.\n");
    exit(1);
}

// --- Run mode -------------------------------------------------------------
define('XFIM_IS_CLI', PHP_SAPI === 'cli');

// --- Error handling -------------------------------------------------------
error_reporting(E_ALL);
ini_set('display_errors', XFIM_IS_CLI ? '1' : '0');
ini_set('log_errors', '1');

// --- Memory ---------------------------------------------------------------
// The importer keeps lookup maps in memory (e.g. attachmap ~50MB on a large
// forum) plus the per-phase working set, so a low PHP CLI memory_limit (some
// hosts default to 64–128M) makes phases like 'dialogs' run out of memory.
// Raise it to a safe floor (raise-only; never lower an already-higher limit,
// and leave -1 / unlimited untouched). Override via env XFIM_MEMORY_LIMIT.
$memWant = getenv('XFIM_MEMORY_LIMIT') ?: '512M';
$toBytes = static function (string $v): int {
    $v = trim($v);
    if ($v === '' || $v === '-1') {
        return -1;
    }
    $unit = strtolower($v[strlen($v) - 1]);
    $num = (int) $v;
    return match ($unit) {
        'g' => $num * 1024 * 1024 * 1024,
        'm' => $num * 1024 * 1024,
        'k' => $num * 1024,
        default => (int) $v,
    };
};
$curLimit = (string) ini_get('memory_limit');
$curBytes = $toBytes($curLimit);
if ($curBytes !== -1 && ($curBytes < $toBytes($memWant))) {
    ini_set('memory_limit', $memWant);
}

// --- Autoloader for the XFIM\ namespace -----------------------------------
spl_autoload_register(static function (string $class): void {
    $prefix = 'XFIM\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = XFIM_DIR . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

// --- Global handler for uncaught exceptions -------------------------------
set_exception_handler(static function (\Throwable $e): void {
    $msg = '[XFIM FATAL] ' . get_class($e) . ': ' . $e->getMessage()
        . ' @ ' . $e->getFile() . ':' . $e->getLine();
    error_log($msg);
    fwrite(STDERR, $msg . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    exit(1);
});
