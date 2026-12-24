<?php
/**
 * Progress — one progress bar per line for the command line.
 *
 * In a terminal the line is redrawn in place. When the output goes to a file
 * (nohup, cron) a plain line is written every 15 seconds instead.
 */

declare(strict_types=1);

namespace XFFM;

final class Progress
{
    private const WIDTH = 16;

    private bool $terminal;
    private bool $unicode;
    private string $label = '';
    private float $started = 0.0;
    private float $drawn = 0.0;
    private int $first = 0;

    public function __construct()
    {
        $this->terminal = function_exists('stream_isatty') && @stream_isatty(STDOUT);
        $locale = getenv('LC_ALL') ?: (getenv('LC_CTYPE') ?: (getenv('LANG') ?: ''));
        $this->unicode = stripos($locale, 'utf') !== false;
    }

    /** @param int $done how much was already done, so that the time left is right after a resume */
    public function start(int $number, int $of, string $label, int $done = 0): void
    {
        $this->label = sprintf('%2d/%d %-23s', $number, $of, $label);
        $this->started = microtime(true);
        $this->drawn = $this->terminal ? 0.0 : $this->started;
        $this->first = $done;
    }

    public function update(int $done, int $total, string $text): void
    {
        $now = microtime(true);
        if ($now - $this->drawn < ($this->terminal ? 0.2 : 15)) {
            return;
        }
        $this->drawn = $now;
        $elapsed = $now - $this->started;
        $left = '';
        if ($elapsed > 3 && $done > $this->first && $total > $done) {
            $left = ' ~' . self::time(($total - $done) * $elapsed / ($done - $this->first));
        }
        // Not 100% before the work is really finished
        $this->write($total > 0 ? min(0.99, $done / $total) : 0.0, $text . $left, false);
    }

    public function finish(string $text): void
    {
        $this->write(1.0, $text . ' ' . self::time(microtime(true) - $this->started), true);
    }

    private function write(float $part, string $text, bool $last): void
    {
        $full = (int) floor($part * self::WIDTH);
        $bar = str_repeat($this->unicode ? '█' : '#', $full);
        $rest = str_repeat($this->unicode ? '░' : '.', self::WIDTH - $full);
        if (!$this->terminal) {
            printf("%s %s%s %3d%% %s\n", $this->label, $bar, $rest, (int) floor($part * 100), $text);
            return;
        }
        // \r returns to the start of the line, \033[K clears what is left of the old text
        printf("\r%s \033[32m%s\033[0m%s %3d%% %s\033[K%s", $this->label, $bar, $rest, (int) floor($part * 100), $text, $last ? "\n" : '');
        flush();
    }

    private static function time(float $seconds): string
    {
        $s = (int) round($seconds);
        if ($s < 60) {
            return $s . 's';
        }
        return $s < 3600 ? intdiv($s, 60) . 'm' : intdiv($s, 3600) . 'h' . sprintf('%02d', intdiv($s % 3600, 60)) . 'm';
    }
}
