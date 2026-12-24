<?php
/**
 * BlobReader — streaming reader for JSONL files from the extracted blob.
 *
 * Memory-safe: reads line by line (generator), never loading the entire
 * file (posts.jsonl can be very large). Supports resume by skipping the first N
 * lines (cursor = number of rows already processed).
 */

declare(strict_types=1);

namespace XFIM;

final class BlobReader
{
    private string $path;

    public function __construct(string $filename)
    {
        $this->path = XFIM_BLOB_DIR . '/' . $filename;
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Quickly count lines (for 'total'); for large files use the manifest instead of this. */
    public function countLines(): int
    {
        if (!$this->exists()) {
            return 0;
        }
        $lines = 0;
        $fp = fopen($this->path, 'rb');
        if ($fp === false) {
            return 0;
        }
        while (!feof($fp)) {
            $buf = fread($fp, 1 << 20);
            if ($buf === false) {
                break;
            }
            $lines += substr_count($buf, "\n");
        }
        fclose($fp);
        return $lines;
    }

    /**
     * Read decoded rows starting from line $skip (0-indexed).
     * Yields [int $lineNumber (1-based), array $data].
     *
     * @return \Generator<int, array{0:int,1:array<string,mixed>}>
     */
    public function each(int $skip = 0): \Generator
    {
        if (!$this->exists()) {
            throw new \RuntimeException('Blob file does not exist: ' . $this->path);
        }
        $fp = fopen($this->path, 'rb');
        if ($fp === false) {
            throw new \RuntimeException('Cannot open: ' . $this->path);
        }
        $line = 0;
        try {
            while (($raw = fgets($fp)) !== false) {
                $line++;
                if ($line <= $skip) {
                    continue;
                }
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                $data = json_decode($raw, true);
                if (!is_array($data)) {
                    continue;
                }
                yield [$line, $data];
            }
        } finally {
            fclose($fp);
        }
    }

    /**
     * Attachments by the post or message they belong to.
     *
     * @param string $type content_type in attachments.jsonl
     * @return array<int,array<int,int>> content_id => attachment ids
     */
    public static function attachmentsOf(string $type): array
    {
        $out = [];
        $reader = new self('attachments.jsonl');
        if ($reader->exists()) {
            foreach ($reader->each() as [, $a]) {
                if (($a['content_type'] ?? '') === $type) {
                    $out[(int) $a['content_id']][] = (int) $a['attachment_id'];
                }
            }
        }
        return $out;
    }
}
