<?php
/**
 * Blob\Builder — assembles a SELF-CONTAINED split-volume export set.
 *
 * Input:  export/current/  (all *.jsonl + manifest.json + integrity_report.json
 *         + files/ bundle with avatars and attachments).
 * Output: export/xf_export_{date}_{hash}/
 *          ├── export_manifest.json   (TOC: volume list + sha256 + import contract)
 *          ├── vol_000_meta.tar       (all JSONL + manifests)
 *          ├── vol_001_media.tar      (files/ bundle, <= volume_bytes)
 *          └── vol_NNN_media.tar
 *
 * Principles:
 *  - SELF-CONTAINED: the set holds both metadata and media; the importer needs no
 *    link to the exporter nor to the original XF folder structure. The file<->post
 *    join is exclusively via staged_path in the JSONL manifests.
 *  - STORE (no compression): media are JPG/PNG -> compression is pointless; the tar
 *    is uncompressed by default.
 *  - RESUMABLE per volume: builds in export/build/, atomic .tmp->final rename per
 *    volume; a repeat call skips finished volumes. The plan is deterministic.
 *  - NUL-separated lists (--null) -> safe for any file names whatsoever.
 */

declare(strict_types=1);

namespace XFFM\Blob;

use XFFM\Database;
use XFFM\State;

final class Builder
{
    private State $state;
    private Database $db;
    private int $volumeBytes;

    /** Metadata files (order = logical); they go into vol_000_meta. */
    private const META_FILES = [
        'user_groups.jsonl',
        'users.jsonl',
        'avatars.jsonl',
        'nodes.jsonl',
        'node_access.jsonl',
        'pages.jsonl',
        'threads.jsonl',
        'posts.jsonl',
        'attachments.jsonl',
        'files_avatars.jsonl',
        'files_attachments.jsonl',
        'conversations.jsonl',
        'conversation_messages.jsonl',
        'conversation_recipients.jsonl',
        'reaction_types.jsonl',
        'reactions.jsonl',
        'audit.jsonl',
        'manifest.json',
        'integrity_report.json',
    ];

    public function __construct(Database $db, State $state, int $volumeBytes = 2000000000)
    {
        $this->db = $db;
        $this->state = $state;
        // Lower bound so a volume does not become absurdly small.
        $this->volumeBytes = max(50000000, $volumeBytes);
    }

    private function currentDir(): string
    {
        return XFFM_EXPORT_DIR . '/current';
    }

    private function buildDir(): string
    {
        return XFFM_EXPORT_DIR . '/build';
    }

    // ------------------------------------------------------------------ build

    /**
     * Build the entire set in one call (CLI). Loops buildNext() to the end.
     *
     * @return array<string,mixed>  finalize summary
     */
    public function build(): array
    {
        do {
            $r = $this->buildNext();
        } while (!$r['all_done']);
        return $r;
    }

    /**
     * Build the next unfinished volume (web heartbeat: one per call).
     * When all are done -> finalize() and return the 'set' summary.
     *
     * @return array{all_done:bool,done:int,total:int,current:?array<string,mixed>,set?:array<string,mixed>}
     */
    public function buildNext(?callable $onProgress = null): array
    {
        $plan = $this->plan();
        $volumes = $plan['volumes'];
        $total = count($volumes);
        $progress = $this->readProgress();

        foreach ($volumes as $i => $vol) {
            $name = (string) $vol['name'];
            $finalPath = $this->buildDir() . '/' . $name;
            if (isset($progress[$name]) && is_file($finalPath)) {
                continue;
            }

            $built = $this->buildVolume($vol, $onProgress);
            $progress[$name] = $built;
            $this->writeProgress($progress);
            $this->state->log('info', 'build', sprintf(
                'volume %d/%d: %s (%s, %d files)',
                $i + 1,
                $total,
                $name,
                $this->human((int) $built['bytes']),
                (int) $built['file_count']
            ));

            $done = count($progress);
            return [
                'all_done' => false,
                'done' => $done,
                'total' => $total,
                'current' => ['name' => $name, 'bytes' => $built['bytes'], 'file_count' => $built['file_count']],
            ];
        }

        // All volumes done -> finalize the set.
        $set = $this->finalize($plan, $progress);
        return [
            'all_done' => true,
            'done' => $total,
            'total' => $total,
            'current' => null,
            'set' => $set,
        ];
    }

    /**
     * Ensure the plan exists (compute it if absent) and return the volume count.
     * Used by the web console to know the total volume count before the first
     * (long) slice.
     *
     * @return array{done:int,total:int,building:bool}
     */
    public function ensurePlan(): array
    {
        $plan = $this->plan();
        return [
            'done' => count($this->readProgress()),
            'total' => count($plan['volumes']),
            'building' => true,
        ];
    }

    /**
     * Current build state (without building).
     *
     * @return array{done:int,total:int,building:bool}
     */
    public function status(): array
    {
        if (!is_file($this->buildDir() . '/plan.json')) {
            return ['done' => 0, 'total' => 0, 'building' => false];
        }
        $plan = $this->plan();
        return [
            'done' => count($this->readProgress()),
            'total' => count($plan['volumes']),
            'building' => true,
        ];
    }

    /** Delete the build/ working directory (fresh build). */
    public function reset(): void
    {
        $this->rrmdir($this->buildDir());
        $this->state->log('info', 'build', 'RESET of build/ working directory');
    }

    // ------------------------------------------------------------------ plan

    /**
     * Deterministic volume plan. Computed once and persisted to build/plan.json.
     *
     * @return array{volumes:array<int,array<string,mixed>>}
     */
    private function plan(): array
    {
        $planPath = $this->buildDir() . '/plan.json';
        if (is_file($planPath)) {
            /** @var array{volumes:array<int,array<string,mixed>>} $p */
            $p = json_decode((string) file_get_contents($planPath), true);
            if (is_array($p) && isset($p['volumes'])) {
                return $p;
            }
        }

        $cur = $this->currentDir();
        if (!is_dir($cur)) {
            throw new \RuntimeException('No export/current — run the export first.');
        }
        if (!is_dir($this->buildDir())) {
            @mkdir($this->buildDir(), 0750, true);
        }

        // The rich manifest must exist in current/ before packing the meta volume.
        $this->writeRichManifest($cur);

        $idx = 0;
        $volumes = [];

        // 1) Meta group: fixed order, only existing files.
        $meta = [];
        foreach (self::META_FILES as $name) {
            $path = $cur . '/' . $name;
            if (is_file($path)) {
                $meta[$name] = (int) filesize($path);
            }
        }
        $this->packGroup($meta, 'meta', $idx, $volumes);

        // 2) Media group: files/ bundle, recursive, sorted (deterministic).
        $media = $this->enumerateMedia($cur);
        $this->packGroup($media, 'media', $idx, $volumes);

        $plan = ['volumes' => $volumes];
        file_put_contents($planPath, (string) json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        return $plan;
    }

    /**
     * Greedy packing of files into volumes <= volumeBytes (a whole file never
     * crosses the volume boundary; an oversized file gets its own volume).
     *
     * @param array<string,int> $files  rel-path => bytes (relative to current/)
     * @param array<int,array<string,mixed>> $volumes
     */
    private function packGroup(array $files, string $kind, int &$idx, array &$volumes): void
    {
        $cur = [];
        $curBytes = 0;
        foreach ($files as $rel => $bytes) {
            if ($cur !== [] && $curBytes + $bytes > $this->volumeBytes) {
                $volumes[] = $this->mkVolume($idx++, $kind, $cur, $curBytes);
                $cur = [];
                $curBytes = 0;
            }
            $cur[] = $rel;
            $curBytes += $bytes;
        }
        if ($cur !== []) {
            $volumes[] = $this->mkVolume($idx++, $kind, $cur, $curBytes);
        }
    }

    /**
     * @param array<int,string> $members
     * @return array<string,mixed>
     */
    private function mkVolume(int $idx, string $kind, array $members, int $estBytes): array
    {
        return [
            'name' => sprintf('vol_%03d_%s.tar', $idx, $kind),
            'kind' => $kind,
            'members' => array_values($members),
            'est_bytes' => $estBytes,
        ];
    }

    /**
     * All files from current/files/, rel-path ('files/...') => bytes, sorted.
     *
     * @return array<string,int>
     */
    private function enumerateMedia(string $cur): array
    {
        $root = $cur . '/files';
        if (!is_dir($root)) {
            return [];
        }
        $out = [];
        $base = strlen($cur) + 1;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if ($f->isFile()) {
                $rel = substr($f->getPathname(), $base); // e.g. files/attachments/0/1-x.jpg
                $out[$rel] = (int) $f->getSize();
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    // --------------------------------------------------------------- packing

    /**
     * Pack a single volume (tar, store) from current/ -> build/<name>.
     * NUL-separated member list; atomic .tmp -> final rename.
     *
     * @param array<string,mixed> $vol
     * @return array{bytes:int,sha256:string,file_count:int,kind:string}
     */
    private function buildVolume(array $vol, ?callable $onProgress = null): array
    {
        $name = (string) $vol['name'];
        /** @var array<int,string> $members */
        $members = $vol['members'];
        $cur = $this->currentDir();
        $tmp = $this->buildDir() . '/' . $name . '.tmp';
        $final = $this->buildDir() . '/' . $name;
        $listFile = $this->buildDir() . '/' . $name . '.list';

        @unlink($tmp);
        // NUL-separated list of names (safe for all characters except NUL).
        file_put_contents($listFile, implode("\0", $members) . "\0");

        $cmd = sprintf(
            'tar --null --no-recursion -C %s -cf %s -T %s 2>&1',
            escapeshellarg($cur),
            escapeshellarg($tmp),
            escapeshellarg($listFile)
        );
        $out = [];
        $rc = 0;
        // $onProgress(bytes, total): packing is the first half of the work, the checksum the second
        if ($onProgress !== null && function_exists('proc_open')) {
            $expected = max(1, (int) ($vol['est_bytes'] ?? 0));
            $log = $tmp . '.log';
            $proc = proc_open($cmd, [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
            if ($proc === false) {
                throw new \RuntimeException("tar could not be started for {$name}");
            }
            while (($status = proc_get_status($proc))['running']) {
                clearstatcache(true, $tmp);
                $onProgress(min($expected, (int) @filesize($tmp)), 2 * $expected);
                usleep(200000);
            }
            $rc = $status['exitcode'];
            proc_close($proc);
            $out = explode("\n", (string) file_get_contents($log));
            @unlink($log);
            clearstatcache(true, $tmp);
        } else {
            exec($cmd, $out, $rc);
        }
        @unlink($listFile);

        if ($rc !== 0 || !is_file($tmp)) {
            @unlink($tmp);
            throw new \RuntimeException("tar failed for {$name} (rc={$rc}): " . implode("\n", array_slice($out, 0, 5)));
        }

        $bytes = (int) filesize($tmp);
        $hash = hash_init('sha256');
        $in = fopen($tmp, 'rb');
        if ($in === false) {
            throw new \RuntimeException("Cannot read {$name}");
        }
        $read = 0;
        while (($chunk = hash_update_stream($hash, $in, 16777216)) > 0) {
            $read += $chunk;
            if ($onProgress !== null) {
                $onProgress($bytes + $read, 2 * $bytes);
            }
        }
        fclose($in);
        if ($read !== $bytes) {
            throw new \RuntimeException("Reading {$name} failed after {$read} of {$bytes} bytes");
        }
        $sha = hash_final($hash);
        rename($tmp, $final);

        return [
            'bytes' => $bytes,
            'sha256' => $sha,
            'file_count' => count($members),
            'kind' => (string) $vol['kind'],
        ];
    }

    // -------------------------------------------------------------- finalize

    /**
     * Write export_manifest.json, clean up working files, and rename build/ to
     * the final xf_export_{ts}_{hash}/ set.
     *
     * @param array{volumes:array<int,array<string,mixed>>} $plan
     * @param array<string,array<string,mixed>> $progress
     * @return array<string,mixed>
     */
    private function finalize(array $plan, array $progress): array
    {
        $volumesOut = [];
        $totalBytes = 0;
        foreach ($plan['volumes'] as $vol) {
            $name = (string) $vol['name'];
            $p = $progress[$name] ?? ['bytes' => 0, 'sha256' => '', 'file_count' => 0, 'kind' => $vol['kind']];
            $totalBytes += (int) $p['bytes'];
            $volumesOut[] = [
                'name' => $name,
                'kind' => (string) $vol['kind'],
                'bytes' => (int) $p['bytes'],
                'sha256' => (string) $p['sha256'],
                'file_count' => (int) $p['file_count'],
            ];
        }

        $rich = null;
        $richPath = $this->currentDir() . '/manifest.json';
        if (is_file($richPath)) {
            $rich = json_decode((string) file_get_contents($richPath), true);
        }

        $setName = 'xf_export_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);

        $manifest = [
            'schema' => 'xffm-export-set',
            'migrator_version' => XFFM_VERSION,
            'format_version' => XFFM_FORMAT_VERSION,
            'generated_at' => date('c'),
            'generated_at_epoch' => time(),
            'set_name' => $setName,
            'delivery' => 'split-volumes',
            'bundle_root' => 'files/',
            'volume_bytes' => $this->volumeBytes,
            'volume_count' => count($volumesOut),
            'total_bytes' => $totalBytes,
            'volumes' => $volumesOut,
            'verify' => 'For each volume compute sha256 and compare with volumes[].sha256.',
            'extract' => 'for v in vol_*.tar; do tar xf "$v" -C <workdir>; done   # reconstructs JSONL + files/ bundle',
            'import_contract' => [
                'metadata' => 'JSONL files at the root of <workdir> (from vol_*_meta.tar).',
                'media_bundle' => '<workdir>/files/  (from vol_*_media.tar).',
                'join_attachment' => 'attachments.jsonl.attachment_id == files_attachments.jsonl.attachment_id -> staged_path (relative to files/).',
                'join_avatar' => 'files_avatars.jsonl.user_id -> staged_path (relative to files/).',
                'post_link' => "attachments.jsonl.content_type=='post' && content_id == post_id; inline position = placeholder [[XF_ATTACH:attachment_id]] in posts.jsonl.",
                'no_source_structure' => 'staged_path is self-describing; the original XF structure (internal_data/...) is NOT required. attachments.jsonl.source_path is only an audit trace.',
            ],
            'manifest' => $rich,
        ];

        $build = $this->buildDir();
        file_put_contents(
            $build . '/export_manifest.json',
            (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );

        // Clean up working files -> only volumes + export_manifest.json remain in the set.
        @unlink($build . '/plan.json');
        @unlink($build . '/progress.json');
        foreach (glob($build . '/*.list') ?: [] as $g) {
            @unlink($g);
        }
        foreach (glob($build . '/*.tmp') ?: [] as $g) {
            @unlink($g);
        }

        $finalDir = XFFM_EXPORT_DIR . '/' . $setName;
        rename($build, $finalDir);
        $this->state->log('success', 'build', sprintf(
            'export set done: %s (%d volumes, %s)',
            $setName,
            count($volumesOut),
            $this->human($totalBytes)
        ));

        return [
            'set_name' => $setName,
            'dir' => $finalDir,
            'volume_count' => count($volumesOut),
            'total_bytes' => $totalBytes,
            'total_bytes_human' => $this->human($totalBytes),
            'volumes' => $volumesOut,
            'manifest' => $manifest,
        ];
    }

    // --------------------------------------------------------------- progress

    /** @return array<string,array<string,mixed>> */
    private function readProgress(): array
    {
        $path = $this->buildDir() . '/progress.json';
        if (!is_file($path)) {
            return [];
        }
        $p = json_decode((string) file_get_contents($path), true);
        return is_array($p) ? $p : [];
    }

    /** @param array<string,array<string,mixed>> $progress */
    private function writeProgress(array $progress): void
    {
        $path = $this->buildDir() . '/progress.json';
        $tmp = $path . '.tmp';
        file_put_contents($tmp, (string) json_encode($progress, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        rename($tmp, $path);
    }

    // ---------------------------------------------------------- rich manifest

    /** Write the detailed manifest.json (statistics/audit/integrity) into current/. */
    private function writeRichManifest(string $dir): void
    {
        $manifest = $this->buildRichManifest($dir);
        file_put_contents(
            $dir . '/manifest.json',
            (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function buildRichManifest(string $dir): array
    {
        $stats = [];
        foreach ($this->state->allTasks() as $t) {
            $stats[(string) $t['name']] = [
                'status' => (string) $t['status'],
                'processed' => (int) $t['processed'],
                'total' => (int) $t['total'],
                'exported' => (int) $this->state->getSetting('exported:' . $t['name'], '0'),
            ];
        }

        $audit = [
            'posts' => $this->state->getAudit('posts'),
            'pages' => $this->state->getAudit('pages'),
            'pms' => $this->state->getAudit('pms'),
            'attachments' => $this->state->getAudit('attachments'),
            'signatures' => $this->state->getAudit('users'),
            'avatars' => $this->state->getAudit('avatars'),
            'stage_avatars' => $this->state->getAudit('stage_avatars'),
            'stage_attachments' => $this->state->getAudit('stage_attachments'),
        ];

        $bundle = [
            'avatars' => [
                'count' => (int) $this->state->getSetting('exported:stage_avatars', '0'),
                'bytes' => (int) $this->state->getSetting('staged_bytes:stage_avatars', '0'),
                'layout' => 'files/avatars/{user_id}.jpg',
            ],
            'attachments' => [
                'count' => (int) $this->state->getSetting('exported:stage_attachments', '0'),
                'bytes' => (int) $this->state->getSetting('staged_bytes:stage_attachments', '0'),
                'layout' => 'files/attachments/{floor(data_id/1000)}/{data_id}-{filename}',
            ],
            'note' => 'Media are INCLUDED in the export set (vol_*_media.tar), they are not transferred separately.',
        ];

        $integrity = null;
        $intPath = $dir . '/integrity_report.json';
        if (is_file($intPath)) {
            $integrity = json_decode((string) file_get_contents($intPath), true);
        }

        return [
            'migrator_version' => XFFM_VERSION,
            'format_version' => XFFM_FORMAT_VERSION,
            'generated_at' => date('c'),
            'generated_at_epoch' => time(),
            'source' => [
                'platform' => 'XenForo',
                'xf_version' => $this->xenforoVersion(),
                'db_name' => $this->db->prefix() !== '' ? $this->dbName() : $this->dbName(),
                'table_prefix' => $this->db->prefix(),
                // Lets the importer recognize old links without asking the admin
                'board_url' => $this->xfOption('boardUrl'),
                'messages_per_page' => (int) $this->xfOption('messagesPerPage') ?: 20,
            ],
            'strategy' => [
                'reaction_strategy' => $this->state->getSetting('reaction_strategy', 'fof_reactions'),
                'attachment_strategy' => $this->state->getSetting('attachment_strategy', 'bundled'),
                'pm_scope' => $this->state->getSetting('pm_scope', 'all'),
            ],
            'statistics' => $stats,
            'audit' => $audit,
            'media_bundle' => $bundle,
            'integrity' => $integrity,
            'notes' => [
                'delivery' => 'Self-contained split-volume set: vol_000_meta.tar (JSONL) + vol_NNN_media.tar (files/ bundle). The importer needs no link to the exporter nor to the original XF structure.',
                'media' => 'A file is joined to a post/user via staged_path in files_attachments.jsonl / files_avatars.jsonl (join by attachment_id / user_id).',
                'avatars' => 'The bundle holds only the original per user; Flarum regenerates the sizes.',
                'placeholders' => 'In content: [[XF_ATTACH:id]], [[XF_USER:id|name]], [[XF_MEDIA:site:id]] — resolved at import time.',
                'content_format' => 'posts/PM content is Markdown source (BBCode->Markdown), the import passes it through the Flarum TextFormatter. pages content is RAW HTML (content_format:html, lossless) — the import keeps it (fof/pages HTML mod) or converts it (Html\\Markdown).',
            ],
        ];
    }

    // ------------------------------------------------------------------ utils

    /** A plain XenForo option value; '' when it cannot be read. */
    private function xfOption(string $id): string
    {
        try {
            $table = $this->db->quoteIdent($this->db->table('option'));
            $v = $this->db->fetchValue("SELECT option_value FROM $table WHERE option_id = ?", [$id]);
        } catch (\Throwable $e) {
            return '';
        }
        return is_scalar($v) ? trim((string) $v) : '';
    }

    private function xenforoVersion(): string
    {
        $path = XFFM_XF_ROOT . '/src/XF.php';
        if (is_file($path)) {
            $src = (string) file_get_contents($path);
            if (preg_match('/\$versionId\s*=\s*(\d+)/', $src, $m)) {
                $v = (int) $m[1];
                $a = intdiv($v, 1000000);
                $bb = intdiv($v % 1000000, 10000);
                $cc = intdiv($v % 10000, 100);
                return sprintf('%d.%d.%d', $a, $bb, $cc);
            }
        }
        return 'unknown';
    }

    private function dbName(): string
    {
        try {
            return (string) $this->db->fetchValue('SELECT DATABASE()');
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function human(int $b): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $f = (float) $b;
        while ($f >= 1024 && $i < count($u) - 1) {
            $f /= 1024;
            $i++;
        }
        return sprintf('%.1f %s', $f, $u[$i]);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
