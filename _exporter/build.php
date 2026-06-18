<?php
/**
 * build.php — assembles a self-contained split-volume export set.
 *
 * CLI:
 *   php build.php           -> continue the build (resume) to the end
 *   php build.php start     -> fresh build (reset build/ then build)
 *   php build.php status    -> build state
 *
 * WEB (AJAX heartbeat, JSON):
 *   ?token=...&action=plan    -> compute the plan, return the volume count
 *           &action=slice     -> build the next volume, return progress
 *           &action=status    -> state
 *           &action=start     -> reset build/ + plan
 *
 * Prerequisite: a finished export (export/current/*.jsonl + files/ bundle).
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Blob\Builder;
use XFFM\Config;
use XFFM\Database;
use XFFM\Security;
use XFFM\State;

(new Security())->enforce();

$config = Config::load();
$db = new Database($config);
$state = new State();
$builder = new Builder($db, $state, (int) $config->get('volume_bytes', 2000000000));

$human = static function (int $b): string {
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $f = (float) $b;
    while ($f >= 1024 && $i < count($u) - 1) {
        $f /= 1024;
        $i++;
    }
    return sprintf('%.1f %s', $f, $u[$i]);
};

// --------------------------------------------------------------------------
// CLI
// --------------------------------------------------------------------------
if (XFFM_IS_CLI) {
    $action = $argv[1] ?? 'continue';

    if ($action === 'status') {
        $s = $builder->status();
        echo "Build: {$s['done']}/{$s['total']} volumes\n";
        exit(0);
    }

    if ($action === 'start') {
        echo "Resetting build/...\n";
        $builder->reset();
    }

    echo "Building export set (CLI loop)...\n";
    $start = microtime(true);
    while (true) {
        $r = $builder->buildNext();
        if ($r['all_done']) {
            $set = $r['set'];
            $elapsed = round(microtime(true) - $start, 1);
            echo "\nSET DONE in {$elapsed}s\n" . str_repeat('=', 64) . "\n";
            echo "Set:   " . $set['set_name'] . "\n";
            echo "Dir:   " . $set['dir'] . "\n";
            echo "Total: " . $set['total_bytes_human'] . " in " . $set['volume_count'] . " volumes\n\n";
            foreach ($set['volumes'] as $v) {
                printf(
                    "  %-22s %10s  %6d files  %s\n",
                    $v['name'],
                    $human((int) $v['bytes']),
                    (int) $v['file_count'],
                    substr((string) $v['sha256'], 0, 16) . '…'
                );
            }
            echo "\nTransfer: copy the entire '" . $set['set_name'] . "/' to the Flarum server.\n";
            break;
        }
        $c = $r['current'];
        printf(
            "[volume %d/%d] %-22s %10s  %d files\n",
            $r['done'],
            $r['total'],
            $c['name'],
            $human((int) $c['bytes']),
            (int) $c['file_count']
        );
    }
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
