<?php
/**
 * Bbcode\Markdown — renders the BBCode AST into CommonMark/GFM Markdown.
 *
 * Special cases that are only resolved at import time remain as stable
 * placeholders (lossless): attachments, @user mentions and media embeds —
 * because the final Flarum URL/format depends on the import configuration.
 *
 *   [ATTACH=full]123[/ATTACH] -> [[XF_ATTACH:123|full]]
 *   [USER=123]Name[/USER]     -> [[XF_USER:123|Name]]
 *   [MEDIA=youtube]ID[/MEDIA] -> [[XF_MEDIA:youtube:ID]]
 *
 * All transformations that lose information (color/size/font/center/spoiler/
 * table...) are recorded in the audit list.
 */

declare(strict_types=1);

namespace XFFM\Bbcode;

final class Markdown
{
    private Parser $parser;

    /** @var array<int,array{tag:string,reason:string}> */
    private array $audit = [];

    public function __construct()
    {
        $this->parser = new Parser();
    }

    /**
     * Convert BBCode to Markdown.
     *
     * @return array{markdown:string,audit:array<int,array{tag:string,reason:string}>}
     */
    public function convert(string $bbcode): array
    {
        $this->audit = [];
        $ast = $this->parser->parse($bbcode);
        $md = $this->render($ast);
        $md = $this->cleanup($md);
        return ['markdown' => $md, 'audit' => $this->audit];
    }

    private function render(Node $node): string
    {
        switch ($node->type) {
            case Node::ROOT:
                return $this->renderChildren($node);
            case Node::TEXT:
                return $this->escapeText($node->text);
            case Node::TAG:
                return $this->renderTag($node);
        }
        return '';
    }

    private function renderChildren(Node $node): string
    {
        $out = '';
        foreach ($node->children as $c) {
            $out .= $this->render($c);
        }
        return $out;
    }

    private function renderTag(Node $node): string
    {
        $name = $node->name;
        switch ($name) {
            // --- Trivial inline ---
            case 'b':
            case 'strong':
                return '**' . $this->renderChildren($node) . '**';
            case 'i':
            case 'em':
                return '*' . $this->renderChildren($node) . '*';
            case 's':
            case 'strike':
                return '~~' . $this->renderChildren($node) . '~~';
            case 'u':
                $this->audit('u', 'underline is not supported in Markdown -> plain text');
                return $this->renderChildren($node);

            // --- Formatting that is lost ---
            case 'color':
            case 'size':
            case 'font':
            case 'bgcolor':
                $this->audit($name, 'inline formatting lost -> plain text');
                return $this->renderChildren($node);
            case 'center':
            case 'left':
            case 'right':
            case 'justify':
            case 'indent':
                $this->audit($name, 'alignment lost -> plain text');
                return $this->renderChildren($node);

            // --- Links / media ---
            case 'url':
                return $this->renderUrl($node);
            case 'email':
                return $this->renderEmail($node);
            case 'img':
                return $this->renderImg($node);
            case 'attach':
                return $this->renderAttach($node);
            case 'user':
                return $this->renderUser($node);
            case 'media':
                return $this->renderMedia($node);

            // --- Blocks ---
            case 'quote':
                return $this->renderQuote($node);
            case 'code':
            case 'icode':
                return $this->renderCode($node);
            // Syntax-highlight tags -> code block with language.
            case 'php':
                return $this->renderCodeLang($node, 'php');
            case 'html':
                return $this->renderCodeLang($node, 'html');

            // YouTube shortcut tags (legacy/vBulletin import) -> media placeholder.
            case 'yt':
            case 'youtube':
            case 'joutube': // common typo variant found in content
                return $this->renderYoutube($node);
            case 'list':
                return $this->renderList($node);
            case 'heading':
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                return $this->renderHeading($node);
            case 'hr':
                return "\n\n---\n\n";
            case 'br':
                return "\n";

            // --- Tables (best-effort GFM) ---
            case 'table':
                return $this->renderTable($node);

            // --- Spoiler ---
            case 'spoiler':
            case 'ispoiler':
                $this->audit($name, 'spoiler -> plain text (target: fof/spoilers at import)');
                return "\n\n" . $this->renderChildren($node) . "\n\n";

            default:
                $this->audit($name, 'unknown tag -> content kept as text');
                return $this->renderChildren($node);
        }
    }

    // --- Individual renderers ----------------------------------------------

    private function renderUrl(Node $node): string
    {
        $inner = $this->renderChildren($node);
        if ($node->attr !== null && $node->attr !== '') {
            $url = $this->stripQuotes($node->attr);
            return '[' . $inner . '](' . $url . ')';
        }
        // [URL]http://...[/URL] -> bare/autolink
        $url = trim($this->plainText($node));
        return $url !== '' ? '<' . $url . '>' : $inner;
    }

    private function renderEmail(Node $node): string
    {
        if ($node->attr !== null && $node->attr !== '') {
            return '[' . $this->renderChildren($node) . '](mailto:' . $this->stripQuotes($node->attr) . ')';
        }
        $addr = trim($this->plainText($node));
        return $addr !== '' ? '<' . $addr . '>' : '';
    }

    private function renderImg(Node $node): string
    {
        $url = trim($this->plainText($node));
        if ($url === '' && $node->attr !== null) {
            $url = $this->stripQuotes($node->attr);
        }
        return $url !== '' ? '![](' . $url . ')' : '';
    }

    private function renderAttach(Node $node): string
    {
        $id = preg_replace('/\D+/', '', $this->plainText($node));
        if ($id === '' || $id === null) {
            $this->audit('attach', 'attach without ID -> skipped');
            return '';
        }
        // Align: legacy [ATTACH=full] -> attr; XenForo 2 [ATTACH type="full"] -> attrs['type'].
        $align = '';
        if ($node->attr !== null && $node->attr !== '') {
            $align = strtolower($this->stripQuotes($node->attr));
        } elseif (isset($node->attrs['type']) && $node->attrs['type'] !== '') {
            $align = strtolower($node->attrs['type']);
        }
        return $align !== '' ? "[[XF_ATTACH:{$id}|{$align}]]" : "[[XF_ATTACH:{$id}]]";
    }

    private function renderUser(Node $node): string
    {
        $name = trim($this->plainText($node));
        $id = $node->attr !== null ? preg_replace('/\D+/', '', $this->stripQuotes($node->attr)) : '';
        if ($id === '' || $id === null) {
            return $name !== '' ? '@' . $name : '';
        }
        return "[[XF_USER:{$id}|{$name}]]";
    }

    private function renderMedia(Node $node): string
    {
        $site = $node->attr !== null ? strtolower($this->stripQuotes($node->attr)) : 'unknown';
        $idRaw = trim($this->plainText($node));
        $id = trim($idRaw);
        if ($id === '') {
            $this->audit('media', 'media without ID -> skipped');
            return '';
        }
        return "[[XF_MEDIA:{$site}:{$id}]]";
    }

    private function renderQuote(Node $node): string
    {
        $inner = trim($this->renderChildren($node));
        $attrib = '';
        if ($node->attr !== null && $node->attr !== '') {
            // Format: "Name, post: 123, member: 45" -> take the name before the comma.
            $raw = $this->stripQuotes($node->attr);
            $name = trim(explode(',', $raw)[0]);
            if ($name !== '') {
                $attrib = $name . ' wrote:';
            }
        }
        $lines = $inner === '' ? [''] : explode("\n", $inner);
        $body = '';
        if ($attrib !== '') {
            $body .= '> **' . $attrib . "**\n>\n";
        }
        foreach ($lines as $line) {
            $body .= '> ' . $line . "\n";
        }
        return "\n\n" . rtrim($body) . "\n\n";
    }

    private function renderCode(Node $node): string
    {
        $lang = $node->attr !== null ? preg_replace('/[^a-zA-Z0-9]/', '', $this->stripQuotes($node->attr)) : '';
        // Reconstruct the CONTENT (children), not the [code] wrapper itself.
        $raw = '';
        foreach ($node->children as $c) {
            $raw .= $this->rawText($c);
        }
        if ($node->name === 'icode') {
            return '`' . str_replace('`', '', $raw) . '`';
        }
        return "\n\n```" . $lang . "\n" . trim($raw, "\n") . "\n```\n\n";
    }

    private function renderCodeLang(Node $node, string $lang): string
    {
        $raw = '';
        foreach ($node->children as $c) {
            $raw .= $this->rawText($c);
        }
        return "\n\n```" . $lang . "\n" . trim($raw, "\n") . "\n```\n\n";
    }

    private function renderYoutube(Node $node): string
    {
        $content = trim($this->plainText($node));
        if ($content === '') {
            $this->audit('youtube', 'youtube tag without ID -> skipped');
            return '';
        }
        $id = $this->extractYoutubeId($content);
        return "[[XF_MEDIA:youtube:{$id}]]";
    }

    private function extractYoutubeId(string $s): string
    {
        // Bare ID (11 characters) or various URL forms.
        if (preg_match('~(?:youtu\.be/|v=|/embed/|/v/)([A-Za-z0-9_-]{6,})~', $s, $m)) {
            return $m[1];
        }
        // Otherwise assume the content is the ID itself (strip whitespace).
        return preg_replace('/\s+/', '', $s) ?? $s;
    }

    private function renderList(Node $node): string
    {
        $ordered = $node->attr !== null && $node->attr !== '' && $node->attr !== 'disc' && $node->attr !== 'circle';
        $items = $this->splitListItems($node);
        if ($items === []) {
            return $this->renderChildren($node);
        }
        $out = "\n\n";
        $i = 1;
        foreach ($items as $item) {
            $text = trim($item);
            if ($text === '') {
                continue;
            }
            // Multi-line items: indent continuations.
            $text = str_replace("\n", "\n  ", $text);
            $out .= ($ordered ? ($i++ . '. ') : '- ') . $text . "\n";
        }
        return $out . "\n";
    }

    /**
     * Split the list's children into items on [*] void markers.
     *
     * @return array<int,string>
     */
    private function splitListItems(Node $node): array
    {
        $items = [];
        $current = null;
        foreach ($node->children as $c) {
            if ($c->type === Node::TAG && $c->name === '*') {
                if ($current !== null) {
                    $items[] = $current;
                }
                $current = '';
                continue;
            }
            if ($current === null) {
                // Skip text before the first [*] (e.g. whitespace).
                if ($c->type === Node::TEXT && trim($c->text) === '') {
                    continue;
                }
                $current = '';
            }
            $current .= $this->render($c);
        }
        if ($current !== null) {
            $items[] = $current;
        }
        return $items;
    }

    private function renderHeading(Node $node): string
    {
        $level = 2;
        if ($node->name !== 'heading' && preg_match('/^h([1-6])$/', $node->name, $m)) {
            $level = (int) $m[1];
        } elseif ($node->attr !== null && ctype_digit($this->stripQuotes($node->attr))) {
            $level = max(1, min(6, (int) $this->stripQuotes($node->attr)));
        }
        $text = trim($this->renderChildren($node));
        return "\n\n" . str_repeat('#', $level) . ' ' . $text . "\n\n";
    }

    private function renderTable(Node $node): string
    {
        $rows = [];
        foreach ($this->findAll($node, 'tr') as $tr) {
            $cells = [];
            foreach ($tr->children as $c) {
                if ($c->type === Node::TAG && ($c->name === 'td' || $c->name === 'th')) {
                    $cells[] = trim(str_replace("\n", ' ', $this->renderChildren($c)));
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        if ($rows === []) {
            $this->audit('table', 'empty/unsupported table -> text');
            return $this->renderChildren($node);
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

    // --- Helpers -----------------------------------------------------------

    /**
     * Shallow text (without markdown escaping) from the subtree — for URL/ID content.
     */
    private function plainText(Node $node): string
    {
        if ($node->type === Node::TEXT) {
            return $node->text;
        }
        $out = '';
        foreach ($node->children as $c) {
            $out .= $this->plainText($c);
        }
        return $out;
    }

    /**
     * Faithfully reconstructed source text (for CODE blocks — no interpretation).
     */
    private function rawText(Node $node): string
    {
        if ($node->type === Node::TEXT) {
            return $node->text;
        }
        if ($node->type === Node::ROOT) {
            $o = '';
            foreach ($node->children as $c) {
                $o .= $this->rawText($c);
            }
            return $o;
        }
        // TAG
        if (isset(['hr' => 1, 'br' => 1, '*' => 1][$node->name])) {
            return '[' . $node->name . ']';
        }
        $open = $node->raw ?? ('[' . $node->name . ($node->attr !== null ? '=' . $node->attr : '') . ']');
        $inner = '';
        foreach ($node->children as $c) {
            $inner .= $this->rawText($c);
        }
        return $open . $inner . '[/' . $node->name . ']';
    }

    /**
     * Find all descendants with the given name (shallow recursion).
     *
     * @return array<int,Node>
     */
    private function findAll(Node $node, string $name): array
    {
        $out = [];
        foreach ($node->children as $c) {
            if ($c->type === Node::TAG && $c->name === $name) {
                $out[] = $c;
            }
            if ($c->children !== []) {
                $out = array_merge($out, $this->findAll($c, $name));
            }
        }
        return $out;
    }

    private function stripQuotes(string $s): string
    {
        $s = trim($s);
        if (strlen($s) >= 2 && ($s[0] === '"' || $s[0] === "'") && $s[strlen($s) - 1] === $s[0]) {
            return substr($s, 1, -1);
        }
        return $s;
    }

    /**
     * Escape markdown meta-characters in literal text so that user
     * content is not interpreted as formatting.
     */
    private function escapeText(string $text): string
    {
        // Escape backslash first, then the other high-risk characters.
        $text = str_replace('\\', '\\\\', $text);
        $text = preg_replace('/([`*_~\[\]])/', '\\\\$1', $text);
        return (string) $text;
    }

    private function cleanup(string $md): string
    {
        $md = str_replace("\r\n", "\n", $md);
        // More than 2 blank lines -> 2.
        $md = preg_replace("/\n{3,}/", "\n\n", $md);
        return trim((string) $md);
    }

    private function audit(string $tag, string $reason): void
    {
        $this->audit[] = ['tag' => $tag, 'reason' => $reason];
    }
}
