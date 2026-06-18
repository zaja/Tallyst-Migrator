<?php
/**
 * PagesExporter — exports XenForo "Page" nodes to pages.jsonl.
 *
 * An XF page = node (xf_node, node_type_id='Page') + meta (xf_page) + content
 * stored as the master template `_page_node.{node_id}` in xf_template (style_id=0,
 * type='public'). The content is HTML (may contain `<xf:...>` tags, `<script>`,
 * ads, `<audio>`/`<iframe>`).
 *
 * LOSSLESS: `content` is RAW HTML (`content_format: "html"`), exported literally.
 * Reason: both XenForo and FoF/Pages work with HTML as content input, so raw
 * HTML is a faithful round-trip. HTML->Markdown is a one-way lossy conversion (the
 * HTML cannot be reconstructed from Markdown), so that decision — as well as
 * stripping scripts/ads/`<xf:>` tags — is DEFERRED to the import (`src/Html/Markdown.php`
 * is available import-side if the target fof/pages is not in HTML mode). This aligns
 * with the principle "lossless exporter, opinionated importer".
 *
 * The 'pages' audit channel is INFORMATIONAL: it does not record losses (there is
 * no conversion), but rather signals to the import what the content contains
 * (script/ads/xf-tag/embed/callback) and what it must decide. The ID is preserved
 * (node_id), `node_name` = slug. Import target: FriendsOfFlarum/Pages.
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Database;
use XFFM\State;

final class PagesExporter extends AbstractExporter
{
    private State $state;

    /** Buffer of audit counters within a batch: tag => ['reason'=>r,'count'=>n]. */
    private array $auditBuffer = [];

    private const AUDIT_CHANNEL = 'pages';

    public function __construct(Database $db, State $state)
    {
        parent::__construct($db);
        $this->state = $state;
    }

    public function taskName(): string
    {
        return 'pages';
    }

    public function outputFilename(): string
    {
        return 'pages.jsonl';
    }

    public function total(): int
    {
        return $this->db->tableExists('page') ? $this->db->count('page') : 0;
    }

    public function fetchRows(int $afterKey, int $limit): array
    {
        // xf_page is core XF; if it (or xf_template) is missing, this phase is a no-op.
        if (!$this->db->tableExists('page')) {
            return [];
        }
        return parent::fetchRows($afterKey, $limit);
    }

    protected function baseSelect(): string
    {
        $page = $this->db->quoteIdent($this->db->table('page'));
        $node = $this->db->quoteIdent($this->db->table('node'));
        $tpl = $this->db->quoteIdent($this->db->table('template'));

        // Content = master template `_page_node.{node_id}` (style_id=0, public).
        // LEFT JOIN: callback pages have no template -> content stays NULL.
        return 'SELECT p.node_id, p.publish_date, p.modified_date, p.view_count,'
            . ' p.list_siblings, p.list_children, p.callback_class, p.callback_method,'
            . ' p.advanced_mode,'
            . ' n.title, n.description, n.node_name, n.parent_node_id,'
            . ' n.display_order, n.display_in_list,'
            . ' t.template AS content'
            . ' FROM ' . $page . ' p'
            . ' JOIN ' . $node . ' n ON n.node_id = p.node_id'
            . " LEFT JOIN " . $tpl . " t"
            . "   ON t.title = CONCAT('_page_node.', p.node_id)"
            . "   AND t.type = 'public' AND t.style_id = 0";
    }

    protected function keyExpression(): string
    {
        return 'p.node_id';
    }

    protected function keyColumn(): string
    {
        return 'node_id';
    }

    public function transform(array $row): ?array
    {
        $html = $row['content'] !== null ? (string) $row['content'] : '';
        $callbackClass = (string) ($row['callback_class'] ?? '');

        $this->audit($html, $callbackClass);

        return [
            'node_id' => (int) $row['node_id'],
            'title' => (string) ($row['title'] ?? ''),
            'node_name' => $row['node_name'] !== null && $row['node_name'] !== '' ? (string) $row['node_name'] : null,
            'description' => (string) ($row['description'] ?? ''),
            // RAW XF HTML (lossless) — NOT cleaned or converted. The import decides.
            'content' => $html,
            'content_format' => 'html',
            'has_content' => $html !== '',
            'callback_class' => $callbackClass,
            'callback_method' => (string) ($row['callback_method'] ?? ''),
            // Dates (epoch) -> import: created_at / edit_time.
            'publish_date' => (int) ($row['publish_date'] ?? 0),
            'modified_date' => (int) ($row['modified_date'] ?? 0),
            'view_count' => (int) ($row['view_count'] ?? 0),
            // Hierarchy/layout flags (lossless; FoF/Pages is flat, the import decides).
            'parent_node_id' => (int) ($row['parent_node_id'] ?? 0),
            'display_order' => (int) ($row['display_order'] ?? 0),
            'display_in_list' => (int) ($row['display_in_list'] ?? 1) === 1,
            'list_siblings' => (int) ($row['list_siblings'] ?? 0) === 1,
            'list_children' => (int) ($row['list_children'] ?? 0) === 1,
            'advanced_mode' => (int) ($row['advanced_mode'] ?? 0) === 1,
        ];
    }

    /**
     * INFORMATIONAL audit (no conversion/loss): signals to the import what the
     * raw HTML contains and what it must decide.
     */
    private function audit(string $html, string $callbackClass): void
    {
        if ($callbackClass !== '') {
            $this->bump('callback_page', 'PHP callback page (xf_page.callback_class) — no static HTML, the import needs manual handling');
        }
        if ($html === '' && $callbackClass === '') {
            $this->bump('empty', 'page with no template content and no callback (empty)');
            return;
        }
        if (strpos($html, '<xf:') !== false || strpos($html, '{$') !== false || strpos($html, '{{') !== false) {
            $this->bump('xf_template_tags', 'content has XF template tags (<xf:...>/{$...}) — the import needs to clean/render them');
        }
        if (stripos($html, '<script') !== false) {
            $this->bump('inline_script', 'content has an inline <script> — FoF/Pages HTML mode keeps it; check security');
        }
        if (stripos($html, 'adsbygoogle') !== false || stripos($html, 'pagead') !== false) {
            $this->bump('ad_code', 'content has ad code (AdSense) — the import likely removes it');
        }
        if (stripos($html, '<audio') !== false || stripos($html, '<video') !== false || stripos($html, '<iframe') !== false) {
            $this->bump('media_embed', 'content has <audio>/<video>/<iframe> — the import must resolve them (raw HTML keeps them)');
        }
    }

    private function bump(string $tag, string $reason): void
    {
        if (!isset($this->auditBuffer[$tag])) {
            $this->auditBuffer[$tag] = ['reason' => $reason, 'count' => 0];
        }
        $this->auditBuffer[$tag]['count']++;
    }

    public function afterBatch(): void
    {
        if ($this->auditBuffer === []) {
            return;
        }
        foreach ($this->auditBuffer as $tag => $info) {
            $this->state->addAudit(self::AUDIT_CHANNEL, (string) $tag, (string) $info['reason'], (int) $info['count']);
        }
        $this->auditBuffer = [];
    }

    public function finalize(): void
    {
        // Flush the remainder, then (re)write the aggregated audit.jsonl (all transform channels).
        $this->afterBatch();
        AuditFile::write($this->state);
    }
}
