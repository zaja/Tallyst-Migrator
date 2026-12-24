<?php

declare(strict_types=1);

namespace Tallyst\XfRedirect\Console;

use Illuminate\Console\Command;
use Tallyst\XfRedirect\MapImporter;

/**
 * redirect:import-map <file> — loads redirects.jsonl by hand. Normally not
 * needed: the migrator's `links` command does this when the extension is on.
 */
class ImportMapCommand extends Command
{
    protected $signature = 'redirect:import-map {file : path to redirects.jsonl}';
    protected $description = 'Load the redirect map written by Tallyst Migrator.';

    public function handle(MapImporter $importer): int
    {
        try {
            $n = $importer->import((string) $this->argument('file'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $this->info("Imported $n records.");
        return 0;
    }
}
