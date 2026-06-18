<?php
/**
 * Support\RedirectMap — emits flarum_import/redirects.jsonl for the premium redirect
 * extension (XF -> Flarum 301).
 *
 * Since the importer preserves IDs (thread id = discussion id, post id = post id,
 * tag.id = node_id, user id ≈ same), most mappings are IDENTITY and are resolved
 * from the live Flarum database. The map carries only what is NOT DERIVABLE:
 *   - meta:    new_base_url (+ posts-per-page for page-N -> post number)
 *   - domain:  own domains (seed: new + www; the admin adds OLD/vB-era domains)
 *   - node:    node_id -> tag_slug (or skipped) — derivable, but useful for
 *              debugging and static export without a DB
 *   - user_x:  reconciliation exceptions (xf_user_id != flarum_user_id)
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
     * @param array<int,string> $extraDomains old/additional domains (e.g. when the domain changes)
     * @return array<string,mixed> statistics
     */
    public function generate(array $extraDomains = []): array
    {
        $db = FlarumApp::db();
        $config = require XFIM_XF_ROOT . '/config.php';
        $baseUrl = rtrim((string) ($config['url'] ?? ''), '/');
        $host = (string) (parse_url($baseUrl, PHP_URL_HOST) ?: '');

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
            'xf_per_page' => 20,       // XF default; change if the forum used something else
            'flarum_per_page' => 20,   // Flarum default (frontend constant)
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
        foreach ($extraDomains as $d) {
            $addHost($d);
        }
        foreach (array_keys($domains) as $h) {
            $write(['type' => 'domain', 'host' => $h]);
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
                    $write(['type' => 'node', 'node_id' => $nid, 'tag_id' => $nid, 'tag_slug' => $tagSlug[$nid]]);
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

        fclose($fp);

        return [
            'file' => $outPath,
            'base_url' => $baseUrl,
            'domains' => count($domains),
            'nodes' => $nodes,
            'node_tags' => $nodeTags,
            'node_skipped' => $nodeSkipped,
            'user_exceptions' => $userX,
        ];
    }
}
