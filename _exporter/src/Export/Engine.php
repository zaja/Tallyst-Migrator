<?php
/**
 * Engine — drives chunked export with a time and memory budget.
 *
 * A single runSlice() call processes as many rows as fit within the
 * time budget (e.g. 20s), then returns control (AJAX heartbeat).
 * Progress is persisted in the SQLite state database -> resume after an interruption.
 *
 * Idempotency: at the start of a slice the output JSONL is truncated to the last
 * committed byte offset, so there are no duplicates even after a crashed run.
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Jsonl\Writer;
use XFFM\State;

final class Engine
{
    private State $state;
    private float $timeBudget;
    private int $chunkSize;
    private int $memoryBudgetPct;

    public function __construct(
        State $state,
        float $timeBudget = 20.0,
        int $chunkSize = 1000,
        int $memoryBudgetPct = 80
    ) {
        $this->state = $state;
        $this->timeBudget = $timeBudget;
        $this->chunkSize = $chunkSize;
        $this->memoryBudgetPct = $memoryBudgetPct;
    }

    /**
     * Prepare a task for a fully fresh run (deletes output and resets the cursor).
     */
    public function reset(ExporterInterface $exp): void
    {
        $path = $this->outputPath($exp);
        if (is_file($path)) {
            @unlink($path);
        }
        $this->state->updateTask($exp->taskName(), 'pending', 0, 0, 0);
        $this->state->setSetting('bytes:' . $exp->taskName(), '0');
        $this->state->setSetting('exported:' . $exp->taskName(), '0');
        $this->state->clearAudit($exp->taskName());
    }

    /**
     * Process a single time slice for the given exporter.
     *
     * @param callable(int,int):void|null $onProgress called with processed and total after each batch
     * @return array{task:string,status:string,processed:int,exported:int,total:int,cursor:int,done:bool,elapsed:float}
     */
    public function runSlice(ExporterInterface $exp, ?callable $onProgress = null): array
    {
        $taskName = $exp->taskName();
        $task = $this->state->task($taskName);

        if ($task['status'] === 'done') {
            return $this->summary($exp, $task, true, 0.0);
        }

        // Initialize total on the first run.
        $total = $task['total'];
        if ($task['status'] === 'pending') {
            $total = $exp->total();
            $this->state->updateTask($taskName, 'running', 0, 0, $total);
            $this->state->log('info', 'export', "start {$taskName}: total={$total}");
        }

        $writer = new Writer($this->outputPath($exp));
        $committedBytes = (int) $this->state->getSetting('bytes:' . $taskName, '0');
        $writer->truncateTo($committedBytes);

        $cursor = $task['cursor'];
        $processed = $task['processed'];
        $exported = (int) $this->state->getSetting('exported:' . $taskName, '0');

        $start = microtime(true);
        $done = false;
        $memLimit = $this->memoryLimitBytes();

        do {
            $rows = $exp->fetchRows($cursor, $this->chunkSize);
            if ($rows === []) {
                $done = true;
                break;
            }

            foreach ($rows as $row) {
                $record = $exp->transform($row);
                if ($record !== null) {
                    $writer->write($record);
                    $exported++;
                }
                $cursor = $exp->keyOf($row);
                $processed++;
            }

            // Commit progress (append + offset + cursor) atomically at the batch level.
            $committedBytes = $writer->flush();
            $this->state->updateTask($taskName, 'running', $cursor, $processed, $total);
            $this->state->setSetting('bytes:' . $taskName, (string) $committedBytes);
            $this->state->setSetting('exported:' . $taskName, (string) $exported);

            // Hook after a committed batch (e.g. flush the audit buffer).
            $exp->afterBatch();
            if ($onProgress !== null) {
                $onProgress($processed, $total);
            }

            gc_collect_cycles();

            // Less than a full batch -> we have reached the end.
            if (count($rows) < $this->chunkSize) {
                $done = true;
                break;
            }
        } while (
            (microtime(true) - $start) < $this->timeBudget
            && ($memLimit <= 0 || memory_get_usage(true) < $memLimit * ($this->memoryBudgetPct / 100))
        );

        $writer->close();

        if ($done) {
            $this->state->updateTask($taskName, 'done', $cursor, $processed, $total);
            $exp->finalize();
            $this->state->log('info', 'export', "done {$taskName}: processed={$processed} exported={$exported}");
        }

        $task = $this->state->task($taskName);
        return $this->summary($exp, $task, $done, microtime(true) - $start, $exported);
    }

    /**
     * @param array{name:string,status:string,cursor:int,processed:int,total:int,updated_at:int} $task
     * @return array{task:string,status:string,processed:int,exported:int,total:int,cursor:int,done:bool,elapsed:float}
     */
    private function summary(ExporterInterface $exp, array $task, bool $done, float $elapsed, ?int $exported = null): array
    {
        if ($exported === null) {
            $exported = (int) $this->state->getSetting('exported:' . $exp->taskName(), '0');
        }
        return [
            'task' => $task['name'],
            'status' => $task['status'],
            'processed' => $task['processed'],
            'exported' => $exported,
            'total' => $task['total'],
            'cursor' => $task['cursor'],
            'done' => $task['status'] === 'done',
            'elapsed' => round($elapsed, 3),
        ];
    }

    public function outputPath(ExporterInterface $exp): string
    {
        return XFFM_EXPORT_DIR . '/current/' . $exp->outputFilename();
    }

    private function memoryLimitBytes(): int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return 0; // no limit
        }
        $unit = strtolower(substr($limit, -1));
        $num = (int) $limit;
        switch ($unit) {
            case 'g': return $num * 1024 * 1024 * 1024;
            case 'm': return $num * 1024 * 1024;
            case 'k': return $num * 1024;
            default:  return (int) $limit;
        }
    }
}
