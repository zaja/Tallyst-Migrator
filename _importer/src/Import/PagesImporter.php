<?php
/**
 * PagesImporter — pages.jsonl -> fof/pages ('pages' table).
 *
 * Imported ONLY if the fof/pages extension is installed (the 'pages' table exists);
 * otherwise the phase is silently skipped.
 *
 * XF "Page" nodes are static pages. Callback (PHP) pages CANNOT be
 * migrated (dynamic code) -> skip + audit. The content is Markdown (the exporter does
 * HTML->Markdown) -> it is parsed through ContentRenderer (placeholders + TextFormatter)
 * and stored as XML (the way fof/pages renders non-HTML pages).
 *
 * ID preservation: page.id = node_id (the node range does not collide with any
 * existing Flarum pages). Run AFTER 'users'/'attachments' (because of the
 * placeholders in the content).
 */

declare(strict_types=1);

namespace XFIM\Import;

use Flarum\Formatter\Formatter;
use XFIM\FlarumApp;
use XFIM\Support\ContentRenderer;
use XFIM\Support\Slug;

final class PagesImporter extends AbstractImporter
{
    private const BATCH = 100;

    public function name(): string
    {
        return 'pages';
    }

    public function run(): void
    {
        $reader = $this->reader('pages.jsonl');
        if (!$reader->exists()) {
            $this->log('pages.jsonl does not exist — skipping.');
            return;
        }

        // Gate: fof/pages must be installed (the 'pages' table).
        $schema = $this->db->getSchemaBuilder();
        if (!$schema->hasTable('pages')) {
            $this->log('fof/pages is not installed (no pages table) — skipping.');
            return;
        }
        $hasHtml = $schema->hasColumn('pages', 'is_html');
        $hasRestricted = $schema->hasColumn('pages', 'is_restricted');

        $formatter = FlarumApp::formatter();
        // Markdown fallback (older export); HTML format goes directly through parse.
        $renderer = new ContentRenderer(
            $formatter,
            $this->state->getMap('user'),
            $this->state->getAttachMap()
        );

        // Existing slugs (uniqueness; Slug::unique keys by the exact slug).
        $usedSlugs = [];
        foreach ($this->db->table('pages')->pluck('slug') as $s) {
            $usedSlugs[(string) $s] = true;
        }

        $task = $this->state->getTask($this->name());
        $skip = $task !== null ? (int) $task['cursor'] : 0;
        $total = $reader->countLines();
        $this->state->ensureTask($this->name(), $total);
        $this->state->updateTask($this->name(), 'running', $skip, $skip);

        $buffer = [];
        $processed = $skip;
        $imported = 0;
        $callbackSkipped = 0;
        $line = $skip;

        foreach ($this->iterate($reader, $skip, $total) as [$line, $row]) {
            $processed++;
            $nodeId = (int) ($row['node_id'] ?? 0);
            $content = (string) ($row['content'] ?? '');
            $hasCallback = trim((string) ($row['callback_class'] ?? '')) !== ''
                || trim((string) ($row['callback_method'] ?? '')) !== '';

            // Callback (PHP) page without static content -> cannot be migrated.
            if ($content === '' && $hasCallback) {
                $this->state->addAudit('pages', 'callback_page',
                    'XF callback (PHP) page -> cannot be migrated, skipped', 1);
                $callbackSkipped++;
                continue;
            }

            $title = trim((string) ($row['title'] ?? '')) ?: ('Page ' . $nodeId);
            $slugBase = (string) ($row['node_name'] ?? '');
            $slug = Slug::unique(Slug::make($slugBase !== '' ? $slugBase : $title), $usedSlugs, $nodeId);

            $created = $this->dt((int) ($row['publish_date'] ?? 0)) ?? date('Y-m-d H:i:s');
            $updated = $this->dt((int) ($row['modified_date'] ?? 0));

            // New format: content_format='html' -> raw HTML (fof/pages "Enable HTML",
            // is_html=1); content is stored as parse(html), render does unparse -> raw.
            // Older format (markdown) -> ContentRenderer + is_html=0.
            $isHtml = (string) ($row['content_format'] ?? 'html') === 'html';
            $rendered = null;
            if ($content !== '') {
                $rendered = $isHtml ? $this->parseHtml($formatter, $content) : $renderer->render($content);
            }

            $rec = [
                'id' => $nodeId,
                'title' => mb_substr($title, 0, 200),
                'slug' => mb_substr($slug, 0, 200),
                'created_at' => $created,
                'updated_at' => $updated,
                'content' => $rendered,
                'is_hidden' => 0,
            ];
            if ($hasHtml) {
                $rec['is_html'] = $isHtml ? 1 : 0;
            }
            if ($hasRestricted) {
                $rec['is_restricted'] = 0;
            }

            $buffer[] = $rec;
            $imported++;

            if (count($buffer) >= self::BATCH) {
                $this->flush($buffer, $processed, $line);
            }
        }

        $this->flush($buffer, $processed, $line);

        if ($renderer->parseFail > 0) {
            $this->state->addAudit('pages', 'parse_failed',
                'TextFormatter parse failed -> fallback', $renderer->parseFail);
        }
        $this->state->updateTask($this->name(), 'done', $processed, $total);
        $this->log("Done: $imported pages imported, $callbackSkipped callback skipped (of $total).");
    }

    /**
     * Parse raw HTML through TextFormatter (the same formatter fof/pages uses to render
     * is_html pages: parse -> XML, render does unparse -> original HTML).
     */
    private function parseHtml(Formatter $formatter, string $html): string
    {
        try {
            return $formatter->parse($html, null, null);
        } catch (\Throwable $e) {
            return '<t><p>' . htmlspecialchars($html, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</p></t>';
        }
    }

    /**
     * @param array<int,array<string,mixed>> $buffer
     */
    private function flush(array &$buffer, int $processed, int $line): void
    {
        if ($buffer === []) {
            return;
        }
        // insertOrIgnore: PK id -> resume-safe.
        $this->db->table('pages')->insertOrIgnore($buffer);
        $this->state->updateTask($this->name(), 'running', $processed, $line);
        $buffer = [];
    }
}
