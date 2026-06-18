<?php
/**
 * Support\Progress — lightweight CLI progress bar (colors, throughput, ETA).
 *
 * TTY-aware: draws an animated bar (carriage-return redraw + ANSI colors) ONLY when
 * STDOUT is a real terminal. When the output is redirected (e.g. `nohup ... > log`), all
 * is a no-op so the log file stays clean (no \r or escape codes). Honors NO_COLOR.
 *
 * No external dependencies. Throttled to ~10 fps so the redraw does not slow the import.
 */

declare(strict_types=1);

namespace XFIM\Support;

final class Progress
{
    private const WIDTH = 24;

    private bool $tty;
    private bool $color;

    private string $label = '';
    private int $total = 0;
    private int $current = 0;
    private int $startCurrent = 0;
    private float $startTime = 0.0;
    private float $lastDraw = 0.0;
    private bool $active = false;

    /** @param bool|null $forceTty override detection (for tests); null = auto. */
    public function __construct(?bool $forceTty = null)
    {
        $this->tty = $forceTty ?? self::detectTty();
        $this->color = $this->tty && getenv('NO_COLOR') === false;
    }

    private static function detectTty(): bool
    {
        if (!defined('STDOUT')) {
            return false;
        }
        if (function_exists('stream_isatty')) {
            return @stream_isatty(STDOUT);
        }
        if (function_exists('posix_isatty')) {
            return @posix_isatty(STDOUT);
        }
        return false;
    }

    public function isTty(): bool
    {
        return $this->tty;
    }

    /** Start the bar for a phase. $current > 0 on resume. */
    public function start(string $label, int $total, int $current = 0): void
    {
        $this->label = $label;
        $this->total = max(0, $total);
        $this->current = $current;
        $this->startCurrent = $current;
        $this->startTime = microtime(true);
        $this->lastDraw = 0.0;
        $this->active = true;
        if ($this->tty) {
            $this->draw();
        }
    }

    /** Set the current progress (throttled redraw). */
    public function set(int $current): void
    {
        $this->current = $current;
        if (!$this->tty || !$this->active) {
            return;
        }
        $now = microtime(true);
        if ($now - $this->lastDraw < 0.1 && $current < $this->total) {
            return;
        }
        $this->draw();
    }

    /** Finish the bar (fill to 100%, new line). */
    public function finish(): void
    {
        if (!$this->active) {
            return;
        }
        if ($this->total > 0) {
            $this->current = $this->total;
        }
        if ($this->tty) {
            $this->draw();
            fwrite(STDOUT, "\n");
        }
        $this->active = false;
    }

    /** Print a log line without breaking the bar (above it, then redraw). */
    public function logLine(string $line): void
    {
        if ($this->tty && $this->active) {
            fwrite(STDOUT, "\r\033[K" . $line . "\n");
            $this->draw();
        } else {
            fwrite(STDOUT, $line . "\n");
        }
    }

    private function draw(): void
    {
        $this->lastDraw = microtime(true);
        fwrite(STDOUT, "\r\033[K" . $this->format());
    }

    /** Assemble the bar line (without \r/clear); separated out for testability. */
    public function format(): string
    {
        $frac = $this->total > 0 ? min(1.0, $this->current / $this->total) : 0.0;
        $pct = (int) round($frac * 100);
        $filled = (int) round($frac * self::WIDTH);
        $bar = $this->c(str_repeat('█', $filled), '32')
            . $this->c(str_repeat('░', self::WIDTH - $filled), '90');

        $elapsed = microtime(true) - $this->startTime;
        $done = $this->current - $this->startCurrent;
        $rate = $elapsed > 0 ? $done / $elapsed : 0.0;
        $eta = ($rate > 0 && $this->total > 0) ? ($this->total - $this->current) / $rate : 0.0;

        // For the first ~0.5s we have no stable rate -> show "—" instead of inflated numbers.
        $warm = $elapsed >= 0.5 && $done > 0;
        $rateStr = $warm ? number_format((int) round($rate)) : '—';
        if ($this->total > 0 && $this->current >= $this->total) {
            $etaStr = '0s';
        } else {
            $etaStr = ($warm && $rate > 0) ? $this->humanTime($eta) : '—';
        }

        return sprintf(
            '%s [%s] %s  %s/%s · %s/s · ETA %s',
            $this->c($this->pad($this->label, 13), '1'),
            $bar,
            $this->c(str_pad($pct . '%', 4, ' ', STR_PAD_LEFT), '36'),
            number_format($this->current),
            number_format($this->total),
            $rateStr,
            $etaStr
        );
    }

    private function c(string $s, string $code): string
    {
        return $this->color ? "\033[{$code}m{$s}\033[0m" : $s;
    }

    private function pad(string $s, int $len): string
    {
        $s = mb_strlen($s) > $len ? mb_substr($s, 0, $len) : $s;
        return $s . str_repeat(' ', max(0, $len - mb_strlen($s)));
    }

    private function humanTime(float $sec): string
    {
        $s = (int) round($sec);
        if ($s < 60) {
            return $s . 's';
        }
        if ($s < 3600) {
            return floor($s / 60) . 'm ' . ($s % 60) . 's';
        }
        return floor($s / 3600) . 'h ' . floor(($s % 3600) / 60) . 'm';
    }
}
