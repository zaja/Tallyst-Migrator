<?php
/**
 * AbstractFilesStager — shared logic for staging files into the bundle layout.
 *
 * "Staging" = for each referenced file create a HARDLINK from the XF folder into
 * the normalized bundle (export/current/files/...). A hardlink on the same filesystem
 * is instant and does NOT consume extra space nor touch the original (read-only preserved).
 * If the hardlink fails (cross-filesystem), it falls back to copy.
 *
 * Idempotent: if the destination already exists, it is left untouched -> resume is safe.
 * The output (files_*.jsonl) is a receipt: one line per staged file.
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Database;
use XFFM\State;

abstract class AbstractFilesStager extends AbstractExporter
{
    protected State $state;

    /** Buffer of audit counters (flushed in afterBatch()). */
    protected array $auditBuffer = [];

    /** Accumulated bytes within the batch (flushed to staged_bytes:<task>). */
    protected int $bytes = 0;

    public function __construct(Database $db, State $state)
    {
        parent::__construct($db);
        $this->state = $state;
    }

    /** Audit channel = taskName (so Engine::reset() clears it). */
    abstract protected function auditChannel(): string;

    /**
     * Hardlink (fallback copy) the source file into the bundle layout.
     * Idempotent: an existing destination is left untouched.
     *
     * @return array{method:string,ok:bool,bytes:int}
     */
    protected function stageFile(string $srcRel, string $stagedRel): array
    {
        $dstAbs = XFFM_EXPORT_DIR . '/current/files/' . $stagedRel;
        if (is_file($dstAbs)) {
            return ['method' => 'exists', 'ok' => true, 'bytes' => (int) @filesize($dstAbs)];
        }
        $srcAbs = XFFM_XF_ROOT . '/' . $srcRel;
        if (!is_file($srcAbs)) {
            return ['method' => 'missing', 'ok' => false, 'bytes' => 0];
        }
        $dir = dirname($dstAbs);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $size = (int) @filesize($srcAbs);
        if (@link($srcAbs, $dstAbs)) {
            return ['method' => 'link', 'ok' => true, 'bytes' => $size];
        }
        if (@copy($srcAbs, $dstAbs)) {
            return ['method' => 'copy', 'ok' => true, 'bytes' => $size];
        }
        return ['method' => 'fail', 'ok' => false, 'bytes' => 0];
    }

    /** Record the staging result in the audit + byte counter. */
    protected function record(string $method, int $bytes): void
    {
        $reason = [
            'link' => 'hardlink into bundle (0 extra space)',
            'copy' => 'copied into bundle (cross-filesystem)',
            'exists' => 'already in bundle (resume / idempotent)',
            'missing' => 'source file does not exist -> skipped',
            'fail' => 'link and copy failed -> skipped',
        ][$method] ?? $method;
        $this->bump('_' . $method, $reason);
        if ($bytes > 0) {
            $this->bytes += $bytes;
        }
    }

    public function afterBatch(): void
    {
        if ($this->bytes > 0) {
            $key = 'staged_bytes:' . $this->taskName();
            $prev = (int) $this->state->getSetting($key, '0');
            $this->state->setSetting($key, (string) ($prev + $this->bytes));
            $this->bytes = 0;
        }
        if ($this->auditBuffer === []) {
            return;
        }
        foreach ($this->auditBuffer as $tag => $info) {
            $this->state->addAudit($this->auditChannel(), (string) $tag, (string) $info['reason'], (int) $info['count']);
        }
        $this->auditBuffer = [];
    }

    public function finalize(): void
    {
        $this->afterBatch();
    }

    protected function bump(string $tag, string $reason): void
    {
        if (!isset($this->auditBuffer[$tag])) {
            $this->auditBuffer[$tag] = ['reason' => $reason, 'count' => 0];
        }
        $this->auditBuffer[$tag]['count']++;
    }
}
