<?php
/**
 * validate.php — runs the Integrity validator (pre-export report).
 *
 * CLI:  php validate.php
 * WEB:  /_exporter/validate.php?token=...   (JSON)
 *
 * Writes the report to export/current/integrity_report.json (goes into the blob).
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Config;
use XFFM\Database;
use XFFM\Integrity\Validator;
use XFFM\Security;
use XFFM\State;

(new Security())->enforce();

$db = new Database(Config::load());
$state = new State();
$report = (new Validator($db, $state))->run();

// Write the report into the current export.
$dir = XFFM_EXPORT_DIR . '/current';
if (!is_dir($dir)) {
    @mkdir($dir, 0750, true);
}
file_put_contents(
    $dir . '/integrity_report.json',
    (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
);

if (XFFM_IS_CLI) {
    $icon = ['ok' => '[ok]  ', 'warn' => '[warn]', 'error' => '[ERR] ', 'info' => '[info]'];
    echo "Integrity report (READ-ONLY)\n" . str_repeat('=', 70) . "\n";
    foreach ($report['checks'] as $c) {
        printf(
            "%s %-44s %12s  %s\n",
            $icon[$c['status']] ?? '      ',
            $c['label'],
            number_format((float) $c['count']),
            $c['detail']
        );
    }
    echo str_repeat('=', 70) . "\n";
    echo $report['ok']
        ? ($report['has_warnings'] ? "RESULT: passes with warnings (review).\n" : "RESULT: clean.\n")
        : "RESULT: there are ERRORS that require a decision before export.\n";
    exit($report['ok'] ? 0 : 2);
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => true] + $report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
