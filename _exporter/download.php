<?php
/**
 * download.php — lists and downloads export sets (split volumes).
 *
 * Sets are OUTSIDE the web root (exporter_data/export/xf_export_.../), so nginx
 * cannot serve them directly — we stream through PHP with token + Range (resume) support.
 *
 *   ?token=...                              -> JSON list of sets + volumes
 *   ?token=...&set=NAME&file=VOLUME         -> stream a single volume (Range OK)
 *
 * Note: for ~5 GB of media, scp/rsync of the whole set folder is recommended; this
 * endpoint is for downloading through the browser when there is no shell access.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Security;

(new Security())->enforce();

$setParam = isset($_GET['set']) ? (string) $_GET['set'] : '';
$fileParam = isset($_GET['file']) ? (string) $_GET['file'] : '';

// --- List of sets (JSON) ----------------------------------------------------
if ($fileParam === '') {
    header('Content-Type: application/json; charset=utf-8');
    $sets = [];
    foreach (glob(XFFM_EXPORT_DIR . '/xf_export_*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = basename($dir);
        $manifestPath = $dir . '/export_manifest.json';
        $volumes = [];
        $total = 0;
        if (is_file($manifestPath)) {
            $m = json_decode((string) file_get_contents($manifestPath), true);
            foreach (($m['volumes'] ?? []) as $v) {
                $volumes[] = [
                    'name' => (string) ($v['name'] ?? ''),
                    'bytes' => (int) ($v['bytes'] ?? 0),
                    'kind' => (string) ($v['kind'] ?? ''),
                    'sha256' => (string) ($v['sha256'] ?? ''),
                ];
                $total += (int) ($v['bytes'] ?? 0);
            }
        }
        $sets[] = [
            'name' => $name,
            'bytes' => $total,
            'mtime' => (int) filemtime($dir),
            'volume_count' => count($volumes),
            'volumes' => $volumes,
            'has_manifest' => is_file($manifestPath),
        ];
    }
    usort($sets, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    echo json_encode(['ok' => true, 'sets' => $sets], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// --- Stream a single volume -------------------------------------------------
$set = basename($setParam);
$file = basename($fileParam);

if ($set !== $setParam || !preg_match('/^xf_export_[0-9_]+_[a-f0-9]{8}$/', $set)) {
    http_response_code(400);
    echo 'Invalid set name.';
    exit;
}
if ($file !== $fileParam || !preg_match('/^(vol_\d{3}_[a-z]+\.tar|export_manifest\.json)$/', $file)) {
    http_response_code(400);
    echo 'Invalid file name.';
    exit;
}

$path = XFFM_EXPORT_DIR . '/' . $set . '/' . $file;
if (!is_file($path)) {
    http_response_code(404);
    echo 'File does not exist.';
    exit;
}

$size = (int) filesize($path);
$mime = str_ends_with($file, '.json') ? 'application/json' : 'application/x-tar';

// Range (resume) support.
$start = 0;
$end = $size - 1;
$isRange = false;
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string) $_SERVER['HTTP_RANGE'], $m)) {
    $isRange = true;
    if ($m[1] !== '') {
        $start = (int) $m[1];
    }
    if ($m[2] !== '') {
        $end = (int) $m[2];
    }
    if ($m[1] === '' && $m[2] !== '') {
        // suffix: the last N bytes
        $start = max(0, $size - (int) $m[2]);
        $end = $size - 1;
    }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $file . '"');
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');

$length = $end - $start + 1;
if ($isRange) {
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}
header('Content-Length: ' . $length);

$fp = fopen($path, 'rb');
if ($fp === false) {
    http_response_code(500);
    exit;
}
if ($start > 0) {
    fseek($fp, $start);
}
$remaining = $length;
$chunk = 1 << 20; // 1 MB
while ($remaining > 0 && !feof($fp)) {
    $read = ($remaining > $chunk) ? $chunk : $remaining;
    $buf = fread($fp, (int) $read);
    if ($buf === false) {
        break;
    }
    echo $buf;
    flush();
    $remaining -= strlen($buf);
}
fclose($fp);
exit;
