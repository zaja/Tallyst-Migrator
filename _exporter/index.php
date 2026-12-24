<?php
/**
 * XenForo -> Flarum Migrator — entry point / dashboard.
 *
 * Phase 1: shows the environment check and the XenForo schema validation.
 * READ-ONLY against the XF database. Web access needs a login (login.php).
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Config;
use XFFM\Database;
use XFFM\Environment;
use XFFM\Schema;
use XFFM\Security;
use XFFM\State;

$security = new Security();
$security->enforcePage();

// Gather the reports
$env = (new Environment())->check();

$dbError = null;
$schema = null;
$prefix = null;
$fullUnicode = null;
try {
    $config = Config::load();
    $prefix = $config->tablePrefix();
    $fullUnicode = $config->isFullUnicode();
    $db = new Database($config);
    $schema = (new Schema($db))->validate();

    // Write basic info into state (for the audit trail).
    $state = new State();
    $state->setSetting('last_dashboard_run', (string) time());
    $state->setSetting('migrator_version', XFFM_VERSION);
} catch (\Throwable $e) {
    $dbError = $e->getMessage();
}

$allOk = $env['ok'] && $dbError === null && $schema !== null && $schema['ok'];

// --------------------------------------------------------------------------
// CLI output
// --------------------------------------------------------------------------
if (XFFM_IS_CLI) {
    $mark = static fn(bool $b): string => $b ? '[OK] ' : '[!!] ';
    echo "Tallyst — XenForo -> Flarum Exporter v" . XFFM_VERSION . " — dashboard (CLI)\n";
    echo str_repeat('=', 64) . "\n\n";

    echo "ENVIRONMENT\n" . str_repeat('-', 64) . "\n";
    foreach ($env['checks'] as $c) {
        echo $mark($c['ok']) . str_pad($c['name'], 28) . ' ' . $c['detail'] . "\n";
    }
    echo "\n";

    if ($dbError !== null) {
        echo "DATABASE: ERROR — {$dbError}\n";
    } else {
        echo "DATABASE / SCHEMA (prefix: {$prefix}, fullUnicode: " . ($fullUnicode ? 'yes' : 'no') . ")\n";
        echo str_repeat('-', 64) . "\n";
        echo "Required tables:\n";
        foreach ($schema['required'] as $t) {
            $cnt = $t['count'] === null ? '-' : number_format((float) $t['count']);
            $detail = !$t['exists'] ? 'DOES NOT EXIST'
                : (empty($t['missing_columns']) ? "rows: {$cnt}" : 'missing columns: ' . implode(',', $t['missing_columns']));
            echo $mark($t['ok']) . str_pad($t['table'], 30) . ' ' . $detail . "\n";
        }
        echo "\nOptional tables:\n";
        foreach ($schema['optional'] as $t) {
            $cnt = $t['count'] === null ? '-' : number_format((float) $t['count']);
            $detail = !$t['exists'] ? 'does not exist (skipped)'
                : (empty($t['missing_columns']) ? "rows: {$cnt}" : 'missing columns: ' . implode(',', $t['missing_columns']));
            echo ($t['exists'] ? '[ok] ' : '[--] ') . str_pad($t['table'], 30) . ' ' . $detail . "\n";
        }
        if (!empty($schema['warnings'])) {
            echo "\nWARNINGS:\n";
            foreach ($schema['warnings'] as $w) {
                echo '  - ' . $w . "\n";
            }
        }
        if (!empty($schema['errors'])) {
            echo "\nERRORS:\n";
            foreach ($schema['errors'] as $er) {
                echo '  - ' . $er . "\n";
            }
        }
    }

    echo "\n" . str_repeat('=', 64) . "\n";
    echo $allOk ? "RESULT: ready for the next phase.\n" : "RESULT: there are problems — see above.\n";
    echo "Data dir: " . XFFM_DATA_DIR . (XFFM_DATA_OUTSIDE_WEBROOT ? " (outside web root)\n" : " (INSIDE web root!)\n");
    echo "Web token: " . (new Security())->token() . "\n";
    exit($allOk ? 0 : 1);
}

// --------------------------------------------------------------------------
// Web (HTML) output
// --------------------------------------------------------------------------
header('Content-Type: text/html; charset=utf-8');
$badge = static function (bool $ok): string {
    return $ok
        ? '<span class="b b-ok">OK</span>'
        : '<span class="b b-err">!</span>';
};
$e = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tallyst &middot; XF &rarr; Flarum Exporter</title>
<style>
  :root { color-scheme: dark; }
  * { box-sizing: border-box; }
  body { margin:0; font:14px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
         background:#0d1117; color:#c9d1d9; padding:32px 24px; }
  h1 { font-size:18px; margin:0 0 4px; color:#fff; display:flex; align-items:baseline; gap:10px; flex-wrap:wrap; }
  .brand { color:#7ee787; font-weight:800; letter-spacing:.3px; }
  .ver { margin-left:auto; background:#161b22; border:1px solid #30363d; border-radius:6px; padding:2px 8px; color:#8b949e; font-size:12px; font-weight:600; }
  h2 { font-size:14px; margin:28px 0 10px; color:#58a6ff; text-transform:uppercase; letter-spacing:.5px; }
  .sub { color:#8b949e; margin:0 0 16px; }
  table { width:100%; border-collapse:collapse; margin-bottom:8px; }
  td,th { text-align:left; padding:6px 10px; border-bottom:1px solid #21262d; vertical-align:top; }
  th { color:#8b949e; font-weight:600; }
  td.detail { color:#8b949e; word-break:break-all; }
  .b { display:inline-block; min-width:22px; text-align:center; border-radius:4px; padding:1px 6px; font-weight:700; font-size:12px; }
  .b-ok { background:#196c2e; color:#fff; }
  .b-err { background:#8e1519; color:#fff; }
  .banner { padding:12px 16px; border-radius:8px; margin-bottom:16px; font-weight:600; }
  .banner.ok { background:#0f3a1b; border:1px solid #196c2e; color:#7ee787; }
  .banner.err { background:#3a0f12; border:1px solid #8e1519; color:#ffa198; }
  .warn { color:#d29922; }
  .err { color:#ffa198; }
  .pill { background:#161b22; border:1px solid #30363d; border-radius:6px; padding:2px 8px; margin-right:6px; color:#8b949e; }
  .card { background:#161b22; border:1px solid #30363d; border-radius:10px; padding:18px 22px; max-width:1000px; margin:0 auto; }
</style>
</head>
<body>
<div class="card">
  <h1><span class="brand">Tallyst</span> XenForo &rarr; Flarum Exporter <span class="ver">v<?= $e(XFFM_VERSION) ?></span></h1>
  <p class="sub">Phase 1 &mdash; environment check and schema validation &middot; <strong>READ-ONLY</strong> against the XenForo database</p>

  <div class="banner <?= $allOk ? 'ok' : 'err' ?>">
    <?= $allOk ? 'System ready for the next phase.' : 'There are problems that must be resolved before continuing.' ?>
  </div>

  <p><a href="console.php" style="color:#7ee787;font-weight:700">Open the export console &rarr;</a></p>

  <p>
    <span class="pill">prefix: <?= $e($prefix ?? '?') ?></span>
    <span class="pill">fullUnicode: <?= $fullUnicode ? 'yes' : 'no' ?></span>
    <span class="pill">data: <?= XFFM_DATA_OUTSIDE_WEBROOT ? 'outside web root' : 'INSIDE web root!' ?></span>
  </p>

  <h2>Environment</h2>
  <table>
    <tr><th style="width:32px"></th><th>Check</th><th>Detail</th></tr>
    <?php foreach ($env['checks'] as $c): ?>
      <tr>
        <td><?= $badge($c['ok']) ?></td>
        <td><?= $e($c['name']) ?><?= $c['critical'] ? '' : ' <span class="pill">info</span>' ?></td>
        <td class="detail"><?= $e($c['detail']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>

  <?php if ($dbError !== null): ?>
    <h2>Database</h2>
    <div class="banner err">Error while connecting/validating: <?= $e($dbError) ?></div>
  <?php else: ?>
    <h2>Required tables</h2>
    <table>
      <tr><th style="width:32px"></th><th>Table</th><th>Rows</th><th>Status</th></tr>
      <?php foreach ($schema['required'] as $t): ?>
        <tr>
          <td><?= $badge($t['ok']) ?></td>
          <td><?= $e($t['table']) ?></td>
          <td class="detail"><?= $t['count'] === null ? '&mdash;' : $e(number_format((float) $t['count'])) ?></td>
          <td class="detail">
            <?php if (!$t['exists']): ?><span class="err">DOES NOT EXIST</span>
            <?php elseif (!empty($t['missing_columns'])): ?><span class="err">missing: <?= $e(implode(', ', $t['missing_columns'])) ?></span>
            <?php else: ?>ok<?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>

    <h2>Optional tables</h2>
    <table>
      <tr><th style="width:32px"></th><th>Table</th><th>Rows</th><th>Status</th></tr>
      <?php foreach ($schema['optional'] as $t): ?>
        <tr>
          <td><?= $t['exists'] ? $badge(empty($t['missing_columns'])) : '<span class="pill">&ndash;</span>' ?></td>
          <td><?= $e($t['table']) ?></td>
          <td class="detail"><?= $t['count'] === null ? '&mdash;' : $e(number_format((float) $t['count'])) ?></td>
          <td class="detail">
            <?php if (!$t['exists']): ?>does not exist (skipped)
            <?php elseif (!empty($t['missing_columns'])): ?><span class="warn">missing: <?= $e(implode(', ', $t['missing_columns'])) ?></span>
            <?php else: ?>ok<?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>

    <?php if (!empty($schema['warnings'])): ?>
      <h2>Warnings</h2>
      <ul><?php foreach ($schema['warnings'] as $w): ?><li class="warn"><?= $e($w) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if (!empty($schema['errors'])): ?>
      <h2>Errors</h2>
      <ul><?php foreach ($schema['errors'] as $er): ?><li class="err"><?= $e($er) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
  <?php endif; ?>
</div>
</body>
</html>
