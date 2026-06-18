<?php
/**
 * AuditFile — shared writer of the aggregated current/audit.jsonl.
 *
 * Transform exporters (posts, pages, ...) record audit entries into state (per channel),
 * and in finalize() call AuditFile::write() which RE-WRITES the entire audit.jsonl
 * from state. State is the source of truth, so the call is idempotent and INDEPENDENT
 * of order: whichever transform exporter finishes last, the file contains the
 * complete set of channels. (File-audit channels — missing avatar/attachment files —
 * intentionally remain in state only; they are pulled by Integrity\Validator.)
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Jsonl\Writer;
use XFFM\State;

final class AuditFile
{
    /** Transform-audit channels that go into audit.jsonl (order = logical). */
    public const CHANNELS = ['posts', 'pages'];

    public static function write(State $state): void
    {
        $writer = new Writer(XFFM_EXPORT_DIR . '/current/audit.jsonl');
        $writer->truncateTo(0); // always rebuilt from the aggregate in state
        foreach (self::CHANNELS as $channel) {
            foreach ($state->getAudit($channel) as $entry) {
                $writer->write([
                    'channel' => $channel,
                    'tag' => $entry['tag'],
                    'reason' => $entry['reason'],
                    'count' => $entry['count'],
                ]);
            }
        }
        $writer->close();
    }
}
