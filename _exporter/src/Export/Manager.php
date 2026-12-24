<?php
/**
 * Manager — orchestrates the sequence of exporters via an AJAX heartbeat.
 *
 * Holds an ordered list of exporters. Each runSlice() call processes a single time
 * slice of the first phase that is not yet done, then returns the aggregate progress.
 * The frontend (or a CLI loop) calls runSlice() until all_done becomes true.
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Config;
use XFFM\Database;
use XFFM\State;

final class Manager
{
    private Database $db;
    private State $state;
    private Engine $engine;

    /** @var array<int,ExporterInterface>|null */
    private ?array $exporters = null;

    public function __construct(Database $db, State $state, Config $config)
    {
        $this->db = $db;
        $this->state = $state;
        $this->engine = new Engine(
            $state,
            (float) $config->get('time_budget_seconds', 20),
            (int) $config->get('chunk_size', 1000),
            (int) $config->get('memory_budget_pct', 80)
        );
    }

    /**
     * Ordered list of exporters (order = execution order).
     *
     * @return array<int,ExporterInterface>
     */
    public function exporters(): array
    {
        if ($this->exporters === null) {
            $this->exporters = [
                new GroupsExporter($this->db),
                new UsersExporter($this->db, $this->state),
                new NodesExporter($this->db),
                new NodeAccessExporter($this->db),
                new PagesExporter($this->db, $this->state),
                new ThreadsExporter($this->db),
                new PostsExporter($this->db, $this->state),
                new AttachmentsExporter($this->db, $this->state),
                new AvatarsExporter($this->db, $this->state),
                new ConversationsExporter($this->db),
                new ConversationMessagesExporter($this->db, $this->state),
                new ConversationRecipientsExporter($this->db),
                new ReactionTypesExporter($this->db),
                new ReactionsExporter($this->db),
                // Staging files into the bundle layout (hardlink) — last, after the meta phases.
                new AvatarFilesStager($this->db, $this->state),
                new AttachmentFilesStager($this->db, $this->state),
                // The following phases (manifest/blob) live outside this list.
            ];
        }
        return $this->exporters;
    }

    /** Every phase of the export is done. */
    public function isFinished(): bool
    {
        foreach ($this->exporters() as $exp) {
            if ($this->state->task($exp->taskName())['status'] !== 'done') {
                return false;
            }
        }
        return true;
    }

    /**
     * Folder of the finished package made from the current export, or null.
     * Packages from earlier exports do not count. console.php decides the same way.
     */
    public function readyPackage(): ?string
    {
        if (!$this->isFinished() || is_file(XFFM_EXPORT_DIR . '/build/plan.json')) {
            return null;
        }
        $finished = max(array_column($this->status(), 'updated_at'));
        $newest = null;
        foreach (glob(XFFM_EXPORT_DIR . '/xf_export_*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_file($dir . '/export_manifest.json') && filemtime($dir) >= $finished
                && ($newest === null || filemtime($dir) > filemtime($newest))) {
                $newest = $dir;
            }
        }
        return $newest;
    }

    /**
     * Reset the entire export (deletes outputs and state of all phases).
     */
    public function reset(): void
    {
        // Full STATE reset: clear all tables (tasks/settings/audit/logs).
        // The state.sqlite file remains (open connection; the token is a separate
        // file). Also covers derivatives that a per-task reset misses (leftover logs,
        // the 'pms' audit channel whose name != taskName). task() lazily recreates the rows.
        $this->state->resetAll();
        // Clear the ENTIRE current/ (all *.jsonl + files/ bundle + derivatives that
        // no exporter owns: audit.jsonl, manifest.json,
        // integrity_report.json) — a fresh run = empty current/. The dir is
        // recreated on the first write (Jsonl\Writer mkdirs it).
        $this->rrmdir(XFFM_EXPORT_DIR . '/current');
        // Also clear the unfinished build/ (the old plan no longer matches a fresh export).
        $this->clearBuildDir();
        $this->state->log('info', 'export', 'RESET of the entire export');
    }

    /**
     * Remove the unfinished export/build/ working directory (stale plan/volumes).
     * Finished sets (xf_export_*) are NOT touched here (see purgeSets()).
     */
    private function clearBuildDir(): void
    {
        $this->rrmdir(XFFM_EXPORT_DIR . '/build');
    }

    /**
     * Delete ALL finished export sets (export/xf_export_*). Used by "Reset"
     * (full reset), not by "start" of a fresh export. Strictly limited to folders
     * that EXACTLY match the xf_export_ pattern within XFFM_EXPORT_DIR.
     *
     * @return int number of deleted sets
     */
    public function purgeSets(): int
    {
        $count = 0;
        foreach (glob(XFFM_EXPORT_DIR . '/xf_export_*', GLOB_ONLYDIR) ?: [] as $dir) {
            // Safety check on the name (same pattern as download.php).
            if (!preg_match('/^xf_export_[0-9_]+_[a-f0-9]{8}$/', basename($dir))) {
                continue;
            }
            $this->rrmdir($dir);
            $count++;
        }
        if ($count > 0) {
            $this->state->log('info', 'export', "RESET: deleted {$count} built sets (blobs)");
        }
        return $count;
    }

    /**
     * Recursively remove a directory (files + subdirectories + the dir itself).
     * No-op if it does not exist. The caller guarantees $dir is within exporter_data.
     */
    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * Process a single slice of the first unfinished phase.
     *
     * @return array{all_done:bool,current:?array<string,mixed>,tasks:array<int,array<string,mixed>>}
     */
    public function runSlice(?callable $onProgress = null): array
    {
        $current = null;
        foreach ($this->exporters() as $exp) {
            $task = $this->state->task($exp->taskName());
            if ($task['status'] !== 'done') {
                $current = $this->engine->runSlice($exp, $onProgress);
                break;
            }
        }

        return [
            'all_done' => $current === null,
            'current' => $current,
            'tasks' => $this->status(),
        ];
    }

    /**
     * Current state of all phases.
     *
     * @return array<int,array<string,mixed>>
     */
    public function status(): array
    {
        $out = [];
        foreach ($this->exporters() as $exp) {
            $task = $this->state->task($exp->taskName());
            $out[] = [
                'task' => $task['name'],
                'file' => $exp->outputFilename(),
                'status' => $task['status'],
                'processed' => $task['processed'],
                'total' => $task['total'],
                'exported' => (int) $this->state->getSetting('exported:' . $task['name'], '0'),
                'updated_at' => $task['updated_at'],
            ];
        }
        return $out;
    }
}
