<?php
/**
 * SignaturesImporter — users.jsonl.signature (Markdown) -> users.signature.
 *
 * Signatures are imported ONLY if the fof/signature extension is enabled. fof/signature
 * stores the signature in the users.signature column as PARSED XML, and it does so through ITS OWN
 * formatter ('fof-signature.formatter' — it has a narrower set of tags than the post formatter,
 * without iframe/embed). That is why here we parse with the same service the extension
 * itself uses to store it (see FoF\Signature\Api\AddUserAttributes::set()).
 *
 * If the extension is not enabled (service not bound / column does not exist), the phase is
 * silently skipped — without it the column does not exist, so there is nowhere to write.
 *
 * Run AFTER 'users' (updates existing rows via idmap 'user').
 * Resume: cursor over users.jsonl.
 */

declare(strict_types=1);

namespace XFIM\Import;

use XFIM\FlarumApp;

final class SignaturesImporter extends AbstractImporter
{
    private const BATCH = 200;

    public function name(): string
    {
        return 'signatures';
    }

    public function run(): void
    {
        $reader = $this->reader('users.jsonl');
        if (!$reader->exists()) {
            $this->log('users.jsonl does not exist — skipping.');
            return;
        }

        $container = FlarumApp::boot();

        // Gate: fof/signature must be enabled (service bound + column exists).
        if (!$container->bound('fof-signature.formatter')
            || !$this->db->getSchemaBuilder()->hasColumn('users', 'signature')) {
            $this->log('fof/signature is not installed/enabled — skipping signatures.');
            return;
        }
        $formatter = $container->make('fof-signature.formatter');

        $userMap = $this->state->getMap('user');
        if ($userMap === []) {
            throw new \RuntimeException('No user mapping — run "users" before "signatures".');
        }

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;
        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        $updates = [];   // [flarum_id => parsed_xml]
        $processed = $skip;
        $imported = 0;
        $unmapped = 0;
        $parseFail = 0;
        $line = $skip;

        foreach ($this->iterate($reader, $skip, $total) as [$line, $row]) {
            $processed++;

            $sig = trim((string) ($row['signature'] ?? ''));
            if ($sig === '') {
                continue;
            }

            $flarumId = $userMap[(int) ($row['user_id'] ?? 0)] ?? null;
            if ($flarumId === null) {
                $unmapped++;
                continue;
            }

            try {
                $parsed = $formatter->parse($sig, null, null);
            } catch (\Throwable $e) {
                $parseFail++;
                continue;
            }

            $updates[$flarumId] = $parsed;
            $imported++;

            if (count($updates) >= self::BATCH) {
                $this->flush($updates, $processed, $line);
            }
        }

        $this->flush($updates, $processed, $line);

        if ($unmapped > 0) {
            $this->state->addAudit('signatures', 'user_unmapped',
                'signature of an unmapped user -> skipped', $unmapped);
        }
        if ($parseFail > 0) {
            $this->state->addAudit('signatures', 'parse_failed',
                'signature formatter parse failed -> skipped', $parseFail);
        }

        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $imported signatures set, $unmapped unmapped, $parseFail parse-fail (of $total).");
    }

    /**
     * Write signatures (differing values -> individual update in a transaction).
     *
     * @param array<int,string> $updates flarum_id => parsed_xml
     */
    private function flush(array &$updates, int $processed, int $line): void
    {
        if ($updates === []) {
            return;
        }
        $this->db->transaction(function () use ($updates) {
            foreach ($updates as $flarumId => $xml) {
                $this->db->table('users')->where('id', $flarumId)->update(['signature' => $xml]);
            }
        });
        $this->state->updateTask($this->name(), 'running', $processed, $line);
        $updates = [];
    }
}
