<?php
/**
 * Support\RedirectMap — writes flarum_import/redirects.jsonl, used by the
 * `rewrite-links` command and by the XF -> Flarum Redirect extension (_redirect/).
 *
 * The importer preserves IDs (thread id = discussion id, post id = post id,
 * tag.id = node_id), so most links are resolved from the live Flarum database.
 * The map carries only what cannot be derived from it:
 *   - meta:       new address + XenForo posts per page
 *   - domain:     domains of the forum, old and new
 *   - path:       folder the old forum lived in (e.g. /community)
 *   - node:       XenForo forums, with their URL name (/forums/name/)
 *   - user_x:     users whose id changed
 *   - attachment: new file address of post attachments. Private message
 *                 attachments are left out on purpose: they must not be reachable.
 */

declare(strict_types=1);

namespace XFIM\Support;

use XFIM\BlobReader;
use XFIM\FlarumApp;
use XFIM\State;

final class RedirectMap
{
    private State $state;

    public function __construct(State $state)
    {
        $this->state = $state;
    }

    /**
     * @param array<int,string> $oldAddresses old forum addresses: "old.com", "https://old.com/community"
     * @return array<string,mixed> statistics
     */
    public function generate(array $oldAddresses = []): array
    {
        $db = FlarumApp::db();
        $config = require XFIM_XF_ROOT . '/config.php';
        $baseUrl = rtrim((string) ($config['url'] ?? ''), '/');
        $host = (string) (parse_url($baseUrl, PHP_URL_HOST) ?: '');

        // The export knows the address XenForo ran on (exporter 1.1+).
        $manifest = XFIM_BLOB_DIR . '/manifest.json';
        $source = is_file($manifest)
            ? (array) (json_decode((string) file_get_contents($manifest), true)['source'] ?? [])
            : [];
        $boardUrl = (string) ($source['board_url'] ?? '');
        if ($boardUrl !== '') {
            array_unshift($oldAddresses, $boardUrl);
        }

        $outPath = XFIM_HOME . '/redirects.jsonl';
        $fp = fopen($outPath, 'wb');
        if ($fp === false) {
            throw new \RuntimeException('Cannot write: ' . $outPath);
        }
        $write = static function (array $rec) use ($fp): void {
            fwrite($fp, json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        };

        // --- meta ---
        $write([
            'type' => 'meta',
            'new_base_url' => $baseUrl,
            'xf_per_page' => (int) ($source['messages_per_page'] ?? 20) ?: 20,
        ]);

        // --- domains (seed: new + www toggle + additional/old) ---
        $domains = [];
        $addHost = static function (string $h) use (&$domains): void {
            $h = strtolower(trim($h));
            if ($h === '') {
                return;
            }
            $domains[$h] = true;
            $domains[str_starts_with($h, 'www.') ? substr($h, 4) : 'www.' . $h] = true;
        };
        if ($host !== '') {
            $addHost($host);
        }
        $paths = [];
        foreach ($oldAddresses as $address) {
            $parts = parse_url(preg_match('#^https?://#i', $address) ? $address : 'http://' . $address);
            if (empty($parts['host'])) {
                throw new \RuntimeException('Not a valid forum address: ' . $address);
            }
            $addHost($parts['host']);
            $path = rtrim($parts['path'] ?? '', '/');
            if ($path !== '') {
                $paths[$path] = true;
            }
        }
        foreach (array_keys($domains) as $h) {
            $write(['type' => 'domain', 'host' => $h]);
        }

        foreach (array_keys($paths) as $path) {
            $write(['type' => 'path', 'path' => $path]);
        }

        // --- node -> tag (tag.id = node_id; skipped node = no tag) ---
        $tagSlug = [];
        foreach ($db->table('tags')->get(['id', 'slug']) as $t) {
            $tagSlug[(int) $t->id] = (string) $t->slug;
        }
        $nodes = 0;
        $nodeTags = 0;
        $nodeSkipped = 0;
        $reader = new BlobReader('nodes.jsonl');
        if ($reader->exists()) {
            foreach ($reader->each() as [, $row]) {
                $nid = (int) ($row['node_id'] ?? 0);
                if ($nid <= 0) {
                    continue;
                }
                $nodes++;
                if (isset($tagSlug[$nid])) {
                    $write(['type' => 'node', 'node_id' => $nid, 'tag_id' => $nid, 'tag_slug' => $tagSlug[$nid], 'node_name' => $row['node_name'] ?? null]);
                    $nodeTags++;
                } else {
                    $write(['type' => 'node', 'node_id' => $nid, 'skipped' => true]);
                    $nodeSkipped++;
                }
            }
        }

        // --- user reconciliation exceptions (xf_id != flarum_id) ---
        $userX = 0;
        foreach ($this->state->getMap('user') as $xf => $fl) {
            if ((int) $xf !== (int) $fl) {
                $write(['type' => 'user_x', 'xf_id' => (int) $xf, 'flarum_id' => (int) $fl]);
                $userX++;
            }
        }

        // --- post attachments -> new file ---
        $attachments = 0;
        $attachMap = $this->state->getAttachMap();
        $reader = new BlobReader('attachments.jsonl');
        if ($attachMap !== [] && $reader->exists()) {
            foreach ($reader->each() as [, $row]) {
                $file = $attachMap[(int) ($row['attachment_id'] ?? 0)] ?? null;
                if ($file === null || ($row['content_type'] ?? '') !== 'post' || !str_starts_with($file['url'], $baseUrl . '/')) {
                    continue;
                }
                $write([
                    'type' => 'attachment',
                    'id' => (int) $row['attachment_id'],
                    'path' => substr($file['url'], strlen($baseUrl)),
                    'post_id' => (int) ($row['content_id'] ?? 0),
                ]);
                $attachments++;
            }
        }

        fclose($fp);

        return [
            'file' => $outPath,
            'base_url' => $baseUrl,
            'domains' => array_keys($domains),
            'paths' => array_keys($paths),
            'board_url' => $boardUrl,
            'attachments' => $attachments,
            'nodes' => $nodes,
            'node_tags' => $nodeTags,
            'node_skipped' => $nodeSkipped,
            'user_exceptions' => $userX,
        ];
    }
}
