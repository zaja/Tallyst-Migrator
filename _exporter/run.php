<?php
/**
 * run.php — export driver.
 *
 * WEB (AJAX heartbeat):
 *   GET/POST ?token=...&action=slice   -> process one time slice, return JSON
 *            &action=status            -> return the current state
 *            &action=start             -> reset current/build + status (fresh run; KEEPS sets)
 *            &action=reset             -> full reset: + deletes ALL built sets (blobs)
 *
 * CLI:
 *   php run.php            -> loop slices to the end (resume an existing run)
 *   php run.php start      -> fresh run (reset then export; keeps sets)
 *   php run.php reset      -> full reset (current/build + delete all sets), no export
 *   php run.php status     -> print state
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Config;
use XFFM\Database;
use XFFM\Export\Manager;
use XFFM\Security;
use XFFM\State;

(new Security())->enforce();

$config = Config::load();
$db = new Database($config);
$state = new State();
$manager = new Manager($db, $state, $config);

// --------------------------------------------------------------------------
// CLI
// --------------------------------------------------------------------------
if (XFFM_IS_CLI) {
    $action = $argv[1] ?? 'continue';

    if ($action === 'status') {
        printStatus($manager->status());
        exit(0);
    }

    if ($action === 'reset') {
        echo "Full reset: current/build + deleting all sets...\n";
        $manager->reset();
        $n = $manager->purgeSets();
        echo "Built sets deleted: {$n}\n";
        exit(0);
    }

    if ($action === 'start') {
        echo "Resetting export...\n";
        $manager->reset();
    }

    echo "Starting export (CLI loop)...\n";
    $iteration = 0;
    while (true) {
        $iteration++;
        $res = $manager->runSlice();
        if ($res['all_done']) {
            echo "\nALL DONE.\n";
            printStatus($res['tasks']);
            break;
        }
        $c = $res['current'];
        printf(
            "[slice %d] %-10s %s/%s (exp:%s) %s %.2fs\n",
            $iteration,
            $c['task'],
            number_format((float) $c['processed']),
            number_format((float) $c['total']),
            number_format((float) $c['exported']),
            $c['done'] ? '[done]' : '...',
            $c['elapsed']
        );
    }
    echo "Output: " . XFFM_EXPORT_DIR . "/current/\n";
    exit(0);
}

// --------------------------------------------------------------------------
// WEB (JSON)
// --------------------------------------------------------------------------
header('Content-Type: application/json; charset=utf-8');
$action = $_GET['action'] ?? $_POST['action'] ?? 'status';

switch ($action) {
    case 'start':
        $manager->reset();
        echo jsonOut(['ok' => true, 'action' => 'start', 'tasks' => $manager->status()]);
        break;

    case 'reset':
        // Full reset: state/current/build + deleting all built sets (blobs).
        $manager->reset();
        $purged = $manager->purgeSets();
        echo jsonOut(['ok' => true, 'action' => 'reset', 'purged_sets' => $purged, 'tasks' => $manager->status()]);
        break;

    case 'slice':
        $res = $manager->runSlice();
        echo jsonOut(['ok' => true, 'action' => 'slice'] + $res);
        break;

    case 'logs':
        $limit = isset($_GET['limit']) ? max(1, min(200, (int) $_GET['limit'])) : 40;
        echo jsonOut(['ok' => true, 'action' => 'logs', 'logs' => $state->recentLogs($limit)]);
        break;

    case 'status':
    default:
        echo jsonOut(['ok' => true, 'action' => 'status', 'tasks' => $manager->status()]);
        break;
}

/** @param array<string,mixed> $data */
function jsonOut(array $data): string
{
    return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** @param array<int,array<string,mixed>> $tasks */
function printStatus(array $tasks): void
{
    echo str_repeat('-', 64) . "\n";
    foreach ($tasks as $t) {
        printf(
            "%-12s %-22s %-9s %s/%s (exp:%s)\n",
            $t['task'],
            $t['file'],
            $t['status'],
            number_format((float) $t['processed']),
            number_format((float) $t['total']),
            number_format((float) $t['exported'])
        );
    }
    echo str_repeat('-', 64) . "\n";
}
