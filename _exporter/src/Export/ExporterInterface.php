<?php
/**
 * ExporterInterface — contract for a single chunked export phase.
 *
 * Engine driven by keyset pagination: fetches rows with a key greater than
 * the current cursor, transforms them and writes to JSONL. Every exporter must
 * have a monotonically increasing integer key (e.g. user_id, post_id).
 */

declare(strict_types=1);

namespace XFFM\Export;

interface ExporterInterface
{
    /** Unique task name (used as the key in the state database). */
    public function taskName(): string;

    /** Name of the output JSONL file (e.g. "users.jsonl"). */
    public function outputFilename(): string;

    /** Total number of rows this phase will process (for progress). */
    public function total(): int;

    /**
     * Fetch the next batch of RAW rows with a key > $afterKey,
     * sorted ascending by key, limited to $limit.
     *
     * @return array<int,array<string,mixed>>
     */
    public function fetchRows(int $afterKey, int $limit): array;

    /**
     * Return the key value (for the cursor) from a raw row.
     */
    public function keyOf(array $row): int;

    /**
     * Transform a raw row into an output record.
     * Return null to skip the row (with an audit entry if needed).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    public function transform(array $row): ?array;

    /**
     * Hook after every committed batch (e.g. flush the audit buffer to state).
     * Called only after the rows have been safely committed.
     */
    public function afterBatch(): void;

    /**
     * Hook when the phase finishes (status -> done). E.g. writing audit.jsonl.
     */
    public function finalize(): void;
}
