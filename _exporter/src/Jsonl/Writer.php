<?php
/**
 * Jsonl\Writer — append-safe JSONL file writer.
 *
 * Idempotent resume: before resuming, the file is truncated to the last
 * confirmed byte offset (truncateTo), which discards unconfirmed rows
 * from a previous crashed run. This way there are no duplicates regardless of interruptions.
 *
 * UTF-8/emoji are preserved (JSON_UNESCAPED_UNICODE). The database is utf8mb4.
 */

declare(strict_types=1);

namespace XFFM\Jsonl;

final class Writer
{
    /** @var resource */
    private $fp;
    private string $path;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(string $path)
    {
        $this->path = $path;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        // 'c+' : read/write, create if it doesn't exist, do NOT truncate on open.
        $fp = fopen($path, 'c+');
        if ($fp === false) {
            throw new \RuntimeException('Cannot open JSONL for writing: ' . $path);
        }
        $this->fp = $fp;
    }

    /**
     * Truncate the file to the given byte offset and position at it.
     * Used at the start of each slice for an idempotent resume.
     */
    public function truncateTo(int $offset): void
    {
        if ($offset < 0) {
            $offset = 0;
        }
        ftruncate($this->fp, $offset);
        fseek($this->fp, $offset);
    }

    /**
     * Write a single record as a JSON line.
     *
     * @param array<string,mixed> $record
     */
    public function write(array $record): void
    {
        $json = json_encode($record, self::JSON_FLAGS);
        if ($json === false) {
            throw new \RuntimeException('json_encode error: ' . json_last_error_msg());
        }
        if (fwrite($this->fp, $json . "\n") === false) {
            throw new \RuntimeException('Error writing to JSONL: ' . $this->path);
        }
    }

    /**
     * Flush the buffer to disk and return the current byte offset (confirmed end).
     */
    public function flush(): int
    {
        fflush($this->fp);
        return ftell($this->fp);
    }

    public function close(): void
    {
        if (is_resource($this->fp)) {
            fflush($this->fp);
            fclose($this->fp);
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    public function __destruct()
    {
        $this->close();
    }
}
