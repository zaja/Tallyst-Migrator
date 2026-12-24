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
 * CLI (see HELP below): php run.php exports and creates the package.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Blob\Builder;
use XFFM\Cli;
use XFFM\Config;
use XFFM\Database;
use XFFM\Export\Manager;
use XFFM\Progress;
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
    $command = Cli::command($argv, ['', 'start', 'status', 'reset'], <<<'HELP'
Exports the forum and creates the package for Flarum. The forum is not changed.

  php _exporter/run.php               Export and create the package. If it was
                                      interrupted, continue where it stopped
  php _exporter/run.php start         Export everything again; finished packages are kept
  php _exporter/run.php status        Show progress
  php _exporter/run.php reset --yes   Delete everything the exporter created,
                                      including finished packages

HELP);

    if ($command === 'status') {
        printStatus($manager->status());
        $dir = $manager->readyPackage();
        if ($dir !== null) {
            echo "Package ready: {$dir}\n";
        } else {
            echo ($manager->isFinished() ? 'The package is still missing.' : 'The export is not finished.')
                . " Continue with: php _exporter/run.php\n";
        }
        exit(0);
    }

    if ($command === 'reset') {
        if (($argv[2] ?? '') !== '--yes') {
            fwrite(STDERR, "This deletes everything the exporter created, INCLUDING finished packages.\n"
                . "The forum is not touched. To do it, run:\n  php _exporter/run.php reset --yes\n");
            exit(1);
        }
        $manager->reset();
        echo 'Deleted. Finished packages removed: ' . $manager->purgeSets() . "\n";
        exit(0);
    }

    if ($command === 'start') {
        $manager->reset();
    }

    $ready = $manager->readyPackage();
    if ($ready !== null) {
        Cli::ready($ready);
        echo "\nTo export again: php _exporter/run.php start\n";
        exit(0);
    }

    echo "Step 1 of 2: reading the forum\n";
    $progress = new Progress();
    $tasks = $manager->status();
    foreach ($tasks as $i => $t) {
        $progress->start($i + 1, count($tasks), $t['task'], $t['processed']);
        if ($t['status'] === 'done') {
            $progress->finish(number_format((float) $t['processed']) . ', done earlier');
            continue;
        }
        $draw = static function (int $done, int $total) use ($progress): void {
            $progress->update($done, $total, number_format((float) $done) . '/' . number_format((float) $total));
        };
        $draw($t['processed'], $t['total']);
        do {
            $current = $manager->runSlice($draw)['current'];
        } while ($current !== null && !$current['done']);
        $progress->finish(number_format((float) ($current['processed'] ?? 0)));
    }
    Cli::package($manager, new Builder($db, $state, (int) $config->get('volume_bytes', 2000000000)));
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
