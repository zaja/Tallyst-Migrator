<?php
/**
 * Cli — command line output shared by run.php and build.php.
 */

declare(strict_types=1);

namespace XFFM;

use XFFM\Blob\Builder;
use XFFM\Export\Manager;

final class Cli
{
    /**
     * The command from the arguments. Anything unknown prints the help instead of
     * starting work by accident.
     *
     * @param array<int,string> $argv
     * @param array<int,string> $commands
     */
    public static function command(array $argv, array $commands, string $help): string
    {
        $command = $argv[1] ?? '';
        if (in_array($command, $commands, true)) {
            return $command;
        }
        $asked = in_array($command, ['help', '--help', '-h'], true);
        fwrite($asked ? STDOUT : STDERR, ($asked ? '' : "Unknown command: {$command}\n\n") . $help);
        exit($asked ? 0 : 2);
    }

    /** Create the package and say where it is. */
    public static function package(Manager $manager, Builder $builder): void
    {
        echo "\nStep 2 of 2: creating the package\n";
        $progress = new Progress();
        $plan = $builder->ensurePlan();
        for ($n = $plan['done'] + 1; ; $n++) {
            $progress->start($n, $plan['total'], 'package file');
            $r = $builder->buildNext(static function (int $done, int $total) use ($progress): void {
                $progress->update($done, $total, $done * 2 < $total ? 'packing' : 'checksum');
            });
            if ($r['all_done']) {
                break;
            }
            $progress->finish(self::human((int) $r['current']['bytes']));
        }
        $dir = $manager->readyPackage();
        if ($dir === null) {
            throw new \RuntimeException('The package was not created. Run the command again.');
        }
        self::ready($dir);
    }

    public static function ready(string $dir): void
    {
        $line = str_repeat('=', 64);
        echo "\n{$line}\nDONE. Your package is ready.\n{$line}\n\nFolder: {$dir}\n\n";
        $files = glob($dir . '/*') ?: [];
        $total = 0;
        foreach ($files as $file) {
            $total += (int) filesize($file);
            printf("  %-24s %10s\n", basename($file), self::human((int) filesize($file)));
        }
        printf("\n%d files, %s. They contain email addresses, password hashes and private messages.\n", count($files), self::human($total));
        echo <<<TEXT

NEXT STEPS, on the Flarum server

  1. Turn on the Flarum extensions you need (README.md, step 1).

  2. Copy the _importer folder into the Flarum folder and run there:

       php _importer/run.php status

     This creates the flarum_import folder and shows where it is.

  3. Copy ALL the files above into flarum_import/incoming/, for example:

       scp {$dir}/* user@flarum-server:/path/to/flarum_import/incoming/

  4. Start the import:

       php _importer/run.php all

TEXT;
    }

    private static function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $size = (float) $bytes;
        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }
        return sprintf('%.1f %s', $size, $units[$i]);
    }
}
