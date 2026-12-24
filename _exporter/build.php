<?php
/**
 * build.php — assembles a self-contained split-volume export set.
 *
 * CLI (see HELP below): only needed to create the package again; run.php does it.
 *
 * WEB (AJAX heartbeat, JSON):
 *   ?token=...&action=plan    -> compute the plan, return the volume count
 *           &action=slice     -> build the next volume, return progress
 *           &action=status    -> state
 *           &action=start     -> reset build/ + plan
 *
 * Refuses to work until the export is finished, or the package would be incomplete.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Blob\Builder;
use XFFM\Cli;
use XFFM\Config;
use XFFM\Database;
use XFFM\Export\Manager;
use XFFM\Security;
use XFFM\State;

(new Security())->enforce();

$config = Config::load();
$db = new Database($config);
$state = new State();
$builder = new Builder($db, $state, (int) $config->get('volume_bytes', 2000000000));

$manager = new Manager($db, $state, $config);
const NOT_FINISHED = 'The export is not finished, so the package would be incomplete. Finish the export first.';

// --------------------------------------------------------------------------
// CLI
// --------------------------------------------------------------------------
if (XFFM_IS_CLI) {
    $command = Cli::command($argv, ['', 'start', 'status'], <<<'HELP'
Creates the package from a finished export. Usually not needed: run.php does this too.

  php _exporter/build.php          Create the package, or continue if interrupted
  php _exporter/build.php start    Create it again from the beginning
  php _exporter/build.php status   Show progress

HELP);

    $ready = $manager->readyPackage();
    if ($command === 'status') {
        $s = $builder->status();
        echo $ready !== null ? "Package ready: {$ready}\n" : "Package files done: {$s['done']} of {$s['total']}\n";
        exit(0);
    }
    if (!$manager->isFinished()) {
        fwrite(STDERR, NOT_FINISHED . "\n  php _exporter/run.php\n");
        exit(1);
    }
    if ($command === 'start') {
        $builder->reset();
    } elseif ($ready !== null) {
        Cli::ready($ready);
        exit(0);
    }
    Cli::package($manager, $builder);
    exit(0);
}

// --------------------------------------------------------------------------
// WEB (JSON)
// --------------------------------------------------------------------------
header('Content-Type: application/json; charset=utf-8');
$action = $_GET['action'] ?? $_POST['action'] ?? 'status';

$out = static function (array $data): void {
    echo (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};

if (in_array($action, ['plan', 'slice'], true) && !$manager->isFinished()) {
    $out(['ok' => false, 'action' => $action, 'error' => NOT_FINISHED, 'done' => 0, 'total' => 0]);
    exit;
}

switch ($action) {
    case 'start':
        $builder->reset();
        $s = $builder->status();
        // plan() is computed on the first slice; here we only confirm the reset.
        $out(['ok' => true, 'action' => 'start'] + $s);
        break;

    case 'plan':
        try {
            $out(['ok' => true, 'action' => 'plan'] + $builder->ensurePlan());
        } catch (\Throwable $e) {
            $out(['ok' => false, 'action' => 'plan', 'error' => $e->getMessage(), 'done' => 0, 'total' => 0]);
        }
        break;

    case 'slice':
        $r = $builder->buildNext();
        $out(['ok' => true, 'action' => 'slice'] + $r);
        break;

    case 'status':
    default:
        $out(['ok' => true, 'action' => 'status'] + $builder->status());
        break;
}
