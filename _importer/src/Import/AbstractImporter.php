<?php
/**
 * AbstractImporter — common base for import phases.
 *
 * Provides: access to the Flarum DB connection, State, blob reading and a simple log.
 * Each phase implements name() and run(). Writes go through the raw query builder in
 * batches (without Eloquent events); recalculation is done separately at the end.
 */

declare(strict_types=1);

namespace XFIM\Import;

use Illuminate\Database\ConnectionInterface;
use XFIM\BlobReader;
use XFIM\FlarumApp;
use XFIM\State;
use XFIM\Support\Progress;

abstract class AbstractImporter
{
    /** Columns added by optional Flarum extensions: table => column => extension. */
    private const OPTIONAL_COLUMNS = [
        'users' => [
            'nickname' => 'flarum/nicknames',
            'suspended_until' => 'flarum/suspend',
            'suspend_reason' => 'flarum/suspend',
        ],
        'discussions' => [
            'is_approved' => 'flarum/approval',
            'is_sticky' => 'flarum/sticky',
            'is_locked' => 'flarum/lock',
        ],
        'posts' => ['is_approved' => 'flarum/approval'],
    ];

    protected ConnectionInterface $db;
    protected State $state;
    protected Progress $progress;

    public function __construct(State $state)
    {
        $this->state = $state;
        $this->db = FlarumApp::db();
        $this->progress = new Progress();
    }

    /**
     * Iterate the blob with a live progress bar (TTY); outside a TTY the bar is a no-op,
     * so existing log lines still report progress. Yields the same [$line,$row] pairs
     * as BlobReader::each(), so the loop body does not change.
     *
     * @return \Generator<int,array{0:int,1:array<string,mixed>}>
     */
    protected function iterate(BlobReader $reader, int $skip, int $total): \Generator
    {
        $this->progress->start($this->name(), $total, $skip);
        $n = $skip;
        foreach ($reader->each($skip) as $item) {
            yield $item;
            $this->progress->set(++$n);
        }
        $this->progress->finish();
    }

    /** Logical name of the phase (key in tasks). */
    abstract public function name(): string;

    /** Execute the phase. */
    abstract public function run(): void;

    protected function reader(string $filename): BlobReader
    {
        return new BlobReader($filename);
    }

    protected function log(string $msg): void
    {
        // Through Progress: if the bar is active (TTY), print above the bar then redraw;
        // otherwise a plain line.
        $this->progress->logLine('[' . date('H:i:s') . '] [' . $this->name() . '] ' . $msg);
    }

    /**
     * Optional columns this Flarum does not have, as keys. Remove them from a row
     * with array_diff_key() before writing it.
     *
     * @return array<string,string> column => extension that adds it
     */
    protected function missingColumns(string $table): array
    {
        $schema = $this->db->getSchemaBuilder();
        $missing = array_filter(
            self::OPTIONAL_COLUMNS[$table] ?? [],
            static fn (string $column): bool => !$schema->hasColumn($table, $column),
            ARRAY_FILTER_USE_KEY
        );
        foreach (array_unique($missing) as $extension) {
            $this->log("NOTE: $extension is not enabled, so its data is not imported.");
        }
        return $missing;
    }

    /** Unix timestamp -> 'Y-m-d H:i:s' or null for 0/negative. */
    protected function dt(int $ts): ?string
    {
        if ($ts <= 0) {
            return null;
        }
        return date('Y-m-d H:i:s', $ts);
    }
}
