<?php
/**
 * Html\Markdown — renders XenForo HTML (page template) into CommonMark/GFM Markdown.
 *
 * Same CONTRACT as Bbcode\Markdown (posts/PM/signatures): convert() returns
 * {markdown, audit[]}, and everything that loses information goes into the audit
 * list. This keeps pages.jsonl consistent with posts.jsonl/conversation_messages.jsonl —
 * `content` is the Markdown source that import passes through the Flarum
 * TextFormatter (parse).
 *
 * Media with a Flarum equivalent stays a stable placeholder (lossless):
 *   <iframe src=".../youtube.../ID"> -> [[XF_MEDIA:youtube:ID]]
 *
 * Everything without a meaningful Markdown/Flarum equivalent (inline <script>, ad
 * blocks, <xf:...> template tags, <audio>/<video>/forms...) is DROPPED with an
 * audit entry — analogous to the loss of color/size/spoiler in BBCode conversion.
 */

declare(strict_types=1);

namespace XFFM\Html;

final class Markdown
{
    /** @var array<int,array{tag:string,reason:string}> */
    private array $audit = [];

    /** Elements that are DROPPED with their entire content (+ audit). tag => [auditTag, reason]. */
    private const DROP = [
        'script'   => ['inline_script', 'inline <script> -> dropped (no Flarum equivalent)'],
        'style'    => ['inline_style', '<style> block -> dropped'],
        'noscript' => ['noscript', '<noscript> -> dropped'],
        'head'     => ['head', '<head> meta -> dropped'],
        'audio'    => ['audio', '<audio> element lost (no Flarum equivalent)'],
        'video'    => ['video', '<video> element lost (no Flarum equivalent)'],
        'object'   => ['object', '<object> embed lost'],
        'embed'    => ['embed', '<embed> lost'],
        'canvas'   => ['canvas', '<canvas> lost'],
        'svg'      => ['svg', '<svg> graphic lost'],
        'form'     => ['form', '<form> (interactive) lost'],
        'input'    => ['form', '<input> (interactive) lost'],
        'button'   => ['form', '<button> (interactive) lost'],
        'select'   => ['form', '<select> (interactive) lost'],
        'textarea' => ['form', '<textarea> (interactive) lost'],
    ];

    /**
     * Convert HTML to Markdown.
     *
     * @return array{markdown:string,audit:array<int,array{tag:string,reason:string}>}
     */
    public function convert(string $html): array
    {
        $this->audit = [];

        if (trim($html) === '') {
            return ['markdown' => '', 'audit' => []];
        }

        // XF/namespaced tags (<xf:...>) and curly expressions ({$..}/{{..}}) — DETECT
        // BEFORE the DOM: the libxml HTML parser silently strips namespaced self-closing
        // tags, so the DOM traversal never sees them. Audit per occurrence (preg_match_all).
        $n = preg_match_all('/<[a-z][a-z0-9]*:[a-z0-9:-]+/i', $html);
        for ($i = 0; $i < $n; $i++) {
            $this->audit('xf_template_tags', 'XF template tag (<ns:...>) -> dropped');
        }
        if (preg_match('/\{\$|\{\{/', $html)) {
            $this->audit('xf_template_tags', 'XF template expressions ({$...}/{{...}}) -> dropped');
        }

        $root = $this->loadDom($html);
        if ($root === null) {
            return ['markdown' => '', 'audit' => $this->audit];
        }

        $md = $this->renderChildren($root, false);
        return ['markdown' => $this->cleanup($md), 'audit' => $this->audit];
    }

    private function loadDom(string $html): ?\DOMElement
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument('1.0', 'UTF-8');
        // UTF-8 hint + wrapper so the fragment has a single root.
        $wrapped = '<?xml encoding="UTF-8"?><div id="__xffm_root__">' . $html . '</div>';
        $ok = $doc->loadHTML($wrapped, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return null;
        }
        $root = $doc->getElementById('__xffm_root__');
        return $root instanceof \DOMElement ? $root : null;
    }

    // --- Rendering ----------------------------------------------------------

    private function renderChildren(\DOMNode $node, bool $pre): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->renderNode($child, $pre);
        }
        return $out;
    }

    private function renderNode(\DOMNode $node, bool $pre): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            $text = (string) $node->nodeValue;
            if (!$pre) {
                // HTML semantics: runs of whitespace -> a single space.
                $text = (string) preg_replace('/\s+/u', ' ', $text);
            }
            return $this->escapeText($text);
        }
        if (!$node instanceof \DOMElement) {
            return ''; // comments, PI, ...
        }

        $name = strtolower($node->nodeName);

        // <xf:...> / namespaced template tags (any name with ':' is XF/namespaced).
        if (strpos($name, ':') !== false) {
            $this->audit('xf_template_tags', 'XF template tag (<' . $name . '>) -> dropped');
            return '';
        }

        // Ad block (AdSense): <ins class="adsbygoogle"> or pagead script.
        if ($name === 'ins' && stripos($node->getAttribute('class'), 'adsbygoogle') !== false) {
            $this->audit('ad_code', 'ad block (AdSense) -> dropped');
            return '';
        }

        if (isset(self::DROP[$name])) {
            [$tag, $reason] = self::DROP[$name];
            $this->audit($tag, $reason);
            return '';
        }

        return $this->renderTag($node, $name, $pre);
    }

    private function renderTag(\DOMElement $node, string $name, bool $pre): string
    {
        switch ($name) {
            // --- Inline ---
            case 'b': case 'strong':
                return '**' . $this->renderChildren($node, $pre) . '**';
            case 'i': case 'em':
                return '*' . $this->renderChildren($node, $pre) . '*';
            case 's': case 'strike': case 'del':
                return '~~' . $this->renderChildren($node, $pre) . '~~';
            case 'u':
                $this->audit('u', 'underline is not supported in Markdown -> plain text');
                return $this->renderChildren($node, $pre);
            case 'code':
                // Inline code (block code goes through <pre>).
                return '`' . str_replace('`', '', $this->plainText($node)) . '`';

            // --- Links / images ---
            case 'a':
                return $this->renderAnchor($node, $pre);
            case 'img':
                return $this->renderImg($node);
            case 'iframe':
                return $this->renderIframe($node);

            // --- Blocks ---
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n---\n\n";
            case 'p': case 'div': case 'section': case 'article':
            case 'header': case 'footer': case 'main': case 'aside':
                return "\n\n" . $this->renderChildren($node, $pre) . "\n\n";
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                return $this->renderHeading($node, (int) substr($name, 1), $pre);
            case 'blockquote':
                return $this->renderBlockquote($node, $pre);
            case 'pre':
                return $this->renderPre($node);
            case 'ul': case 'ol':
                return $this->renderList($node, $name === 'ol', $pre);
            case 'table':
                return $this->renderTable($node, $pre);

            // Transparent wrappers (span, font, small, sub, sup, abbr, label...).
            default:
                return $this->renderChildren($node, $pre);
        }
    }

    private function renderAnchor(\DOMElement $node, bool $pre): string
    {
        $inner = trim($this->renderChildren($node, $pre));
        $href = trim($node->getAttribute('href'));
        if ($href === '' || $href === '#') {
            return $inner; // anchor without a real destination -> text only
        }
        if ($inner === '') {
            return '<' . $href . '>';
        }
        return '[' . $inner . '](' . $href . ')';
    }

    private function renderImg(\DOMElement $node): string
    {
        $src = trim($node->getAttribute('src'));
        if ($src === '') {
            return '';
        }
        $alt = trim($node->getAttribute('alt'));
        return '![' . $this->escapeText($alt) . '](' . $src . ')';
    }

    private function renderIframe(\DOMElement $node): string
    {
        $src = trim($node->getAttribute('src'));
        if ($src !== '' && preg_match('~(?:youtube\.com|youtu\.be|youtube-nocookie\.com)/(?:embed/|v/|watch\?v=)?([A-Za-z0-9_-]{6,})~', $src, $m)) {
            return "[[XF_MEDIA:youtube:{$m[1]}]]";
        }
        $this->audit('iframe', '<iframe> embed lost (src: ' . ($src !== '' ? 'external' : 'empty') . ')');
        return '';
    }

    private function renderHeading(\DOMElement $node, int $level, bool $pre): string
    {
        $level = max(1, min(6, $level));
        $text = trim((string) preg_replace('/\s+/u', ' ', $this->renderChildren($node, $pre)));
        if ($text === '') {
            return '';
        }
        return "\n\n" . str_repeat('#', $level) . ' ' . $text . "\n\n";
    }

    private function renderBlockquote(\DOMElement $node, bool $pre): string
    {
        $inner = trim($this->renderChildren($node, $pre));
        if ($inner === '') {
            return '';
        }
        $body = '';
        foreach (explode("\n", $inner) as $line) {
            $body .= '> ' . $line . "\n";
        }
        return "\n\n" . rtrim($body) . "\n\n";
    }

    private function renderPre(\DOMElement $node): string
    {
        // Content verbatim (pre formatting); even if it has <code>, still raw text.
        $raw = $this->plainText($node);
        return "\n\n```\n" . trim($raw, "\n") . "\n```\n\n";
    }

    private function renderList(\DOMElement $node, bool $ordered, bool $pre): string
    {
        $out = "\n\n";
        $i = 1;
        $any = false;
        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement || strtolower($child->nodeName) !== 'li') {
                continue;
            }
            $text = trim((string) preg_replace('/[ \t]*\n[ \t]*/', "\n", $this->renderChildren($child, $pre)));
            if ($text === '') {
                continue;
            }
            $any = true;
            // Multi-line items: indent continuations.
            $text = str_replace("\n", "\n  ", $text);
            $out .= ($ordered ? ($i++ . '. ') : '- ') . $text . "\n";
        }
        return $any ? $out . "\n" : '';
    }

    private function renderTable(\DOMElement $node, bool $pre): string
    {
        $rows = [];
        foreach ($this->findAll($node, 'tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $c) {
                if ($c instanceof \DOMElement && in_array(strtolower($c->nodeName), ['td', 'th'], true)) {
                    $cells[] = trim(str_replace("\n", ' ', $this->renderChildren($c, $pre)));
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        if ($rows === []) {
            $this->audit('table', 'empty/unsupported table -> text');
            return $this->renderChildren($node, $pre);
        }
        $this->audit('table', 'table converted to GFM (best-effort)');
        $cols = max(array_map('count', $rows));
        $out = "\n\n";
        foreach ($rows as $idx => $cells) {
            $cells = array_pad($cells, $cols, '');
            $out .= '| ' . implode(' | ', $cells) . " |\n";
            if ($idx === 0) {
                $out .= '| ' . implode(' | ', array_fill(0, $cols, '---')) . " |\n";
            }
        }
        return $out . "\n";
    }

    // --- Helpers ------------------------------------------------------------

    /** Shallow text of the subtree (decoded, without markdown escaping). */
    private function plainText(\DOMNode $node): string
    {
        return (string) $node->textContent;
    }

    /**
     * Find all descendants with the given name.
     *
     * @return array<int,\DOMElement>
     */
    private function findAll(\DOMElement $node, string $name): array
    {
        $out = [];
        foreach ($node->getElementsByTagName($name) as $el) {
            $out[] = $el;
        }
        return $out;
    }

    /** Escape markdown meta-characters in literal text. */
    private function escapeText(string $text): string
    {
        $text = str_replace('\\', '\\\\', $text);
        return (string) preg_replace('/([`*_~\[\]])/', '\\\\$1', $text);
    }

    private function cleanup(string $md): string
    {
        $md = str_replace("\r\n", "\n", $md);
        // Trim trailing space at the end of lines.
        $md = (string) preg_replace('/[ \t]+\n/', "\n", $md);
        // More than 2 blank lines -> 2.
        $md = (string) preg_replace("/\n{3,}/", "\n\n", $md);
        return trim($md);
    }

    private function audit(string $tag, string $reason): void
    {
        $this->audit[] = ['tag' => $tag, 'reason' => $reason];
    }
}
