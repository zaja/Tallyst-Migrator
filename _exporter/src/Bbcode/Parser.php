<?php
/**
 * Bbcode\Parser — lexer + parser of BBCode into an AST (Node tree).
 *
 * Approach: preg_split with DELIM_CAPTURE isolates tags from text, then a
 * stack-based parser builds the tree. Robust against:
 *  - nested identical tags ([QUOTE][QUOTE][/QUOTE][/QUOTE]),
 *  - unclosed tags (opening tag becomes literal text),
 *  - orphan closing tags (become literal text),
 *  - random square brackets in text ([kwh], [1]) -> stay as text.
 *
 * No backtracking regex on the content => no catastrophic backtracking.
 */

declare(strict_types=1);

namespace XFFM\Bbcode;

final class Parser
{
    /** Void tags (no closing tag): list-item, horizontal rule, line break. */
    private const VOID = ['*' => true, 'hr' => true, 'br' => true];

    /**
     * Parse a BBCode string into an AST.
     */
    public function parse(string $input): Node
    {
        $tokens = $this->lex($input);

        $root = Node::root();
        /** @var array<int,Node> $stack */
        $stack = [$root];

        foreach ($tokens as $tok) {
            if ($tok['type'] === 'text') {
                $this->top($stack)->add(Node::text($tok['value']));
                continue;
            }

            if ($tok['type'] === 'open') {
                $name = $tok['name'];
                if (isset(self::VOID[$name])) {
                    $leaf = Node::tag($name, $tok['attr'], $tok['attrs'], $tok['raw']);
                    $this->top($stack)->add($leaf);
                    continue;
                }
                $node = Node::tag($name, $tok['attr'], $tok['attrs'], $tok['raw']);
                $this->top($stack)->add($node);
                $stack[] = $node; // open optimistically
                continue;
            }

            // close
            $name = $tok['name'];
            $idx = $this->findOpenOnStack($stack, $name);
            if ($idx === -1) {
                // No pair -> literal text of the closing tag.
                $this->top($stack)->add(Node::text('[/' . $name . ']'));
                continue;
            }
            // Everything above the found opening tag is unclosed -> flatten to text.
            for ($i = count($stack) - 1; $i > $idx; $i--) {
                $this->flatten($stack[$i]);
                array_pop($stack);
            }
            // Close the target node.
            array_pop($stack);
        }

        // Remaining unclosed tags -> flatten to literal text.
        for ($i = count($stack) - 1; $i >= 1; $i--) {
            $this->flatten($stack[$i]);
        }

        return $root;
    }

    /**
     * Tokenization. Returns an array of tokens:
     *   ['type'=>'text','value'=>...]
     *   ['type'=>'open','name'=>...,'attr'=>?...]
     *   ['type'=>'close','name'=>...]
     */
    private function lex(string $input): array
    {
        $parts = preg_split(
            '/(\[[^\[\]\n]{1,200}\])/',
            $input,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        );
        if ($parts === false) {
            return [['type' => 'text', 'value' => $input]];
        }

        $tokens = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            // Closing tag: [/name] (with optional vBulletin :hash suffix, e.g. [/youtube:fdced]).
            if (preg_match('/^\[\/([a-zA-Z\*][a-zA-Z0-9]*)(?::[A-Za-z0-9]+)?\]$/', $part, $m)) {
                $tokens[] = ['type' => 'close', 'name' => strtolower($m[1])];
                continue;
            }
            // Opening tag: [name], [name=attr] or [name attr="v" attr2="v2"] (XenForo 2).
            if (preg_match('/^\[([a-zA-Z\*][a-zA-Z0-9]*)(.*)\]$/s', $part, $m)) {
                $name = strtolower($m[1]);
                $tail = $m[2];
                if ($tail === '') {
                    // [name]
                    $tokens[] = ['type' => 'open', 'name' => $name, 'attr' => null, 'attrs' => [], 'raw' => $part];
                    continue;
                }
                if ($tail[0] === '=') {
                    // [name=value] / [name="value"] (value may contain commas/spaces)
                    $val = $this->stripQuotes(substr($tail, 1));
                    $tokens[] = ['type' => 'open', 'name' => $name, 'attr' => $val, 'attrs' => [], 'raw' => $part];
                    continue;
                }
                // [name attr="v" ...] -> named attributes; must start with whitespace and contain '='.
                if (preg_match('/^\s/', $tail) && strpos($tail, '=') !== false) {
                    $attrs = $this->parseNamedAttrs($tail);
                    if ($attrs !== []) {
                        $tokens[] = ['type' => 'open', 'name' => $name, 'attr' => null, 'attrs' => $attrs, 'raw' => $part];
                        continue;
                    }
                }
                // vBulletin legacy option-hash: [name:5hex] (e.g. [youtube:fdced]) -> treat as [name].
                // Tight match (only :alnum, no spaces) so it doesn't catch user text like "[Edit: ...]".
                if (preg_match('/^:[A-Za-z0-9]+$/', $tail)) {
                    $tokens[] = ['type' => 'open', 'name' => $name, 'attr' => null, 'attrs' => [], 'raw' => $part];
                    continue;
                }
                // Does not look like a valid tag -> literal text.
                $tokens[] = ['type' => 'text', 'value' => $part];
                continue;
            }
            // Everything else is text (including random brackets).
            $tokens[] = ['type' => 'text', 'value' => $part];
        }
        return $tokens;
    }

    /**
     * Parse named attributes from the opening tag's tail: ' type="full" alt="x.jpg"'.
     * Supports quotes ("..." / '...') and bare values.
     *
     * @return array<string,string>
     */
    private function parseNamedAttrs(string $tail): array
    {
        $attrs = [];
        if (preg_match_all('/([a-zA-Z][a-zA-Z0-9_-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|(\S+))/', $tail, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $key = strtolower($m[1]);
                if (($m[2] ?? '') !== '') {
                    $val = $m[2];
                } elseif (($m[3] ?? '') !== '') {
                    $val = $m[3];
                } else {
                    $val = $m[4] ?? '';
                }
                $attrs[$key] = $val;
            }
        }
        return $attrs;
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
     * Find the stack index of the nearest open tag with the given name.
     *
     * @param array<int,Node> $stack
     */
    private function findOpenOnStack(array $stack, string $name): int
    {
        for ($i = count($stack) - 1; $i >= 1; $i--) {
            if ($stack[$i]->type === Node::TAG && $stack[$i]->name === $name) {
                return $i;
            }
        }
        return -1;
    }

    /**
     * Convert an unclosed tag node into literal text: in the parent, replace
     * that node with [opening tag text] + its children.
     */
    private function flatten(Node $node): void
    {
        // Opening tag as literal text (e.g. "[b]" or "[quote=name]").
        $open = $node->raw ?? ('[' . $node->name . ($node->attr !== null ? '=' . $node->attr : '') . ']');
        $children = $node->children;

        // Convert the node into a ROOT fragment that renders as a concatenation
        // of children: first the literal opening tag, then its original children.
        $node->type = Node::ROOT;
        $node->name = '';
        $node->attr = null;
        $node->text = '';
        $node->children = [];
        $node->add(Node::text($open));
        foreach ($children as $c) {
            $node->add($c);
        }
    }

    /** @param array<int,Node> $stack */
    private function top(array $stack): Node
    {
        return $stack[count($stack) - 1];
    }
}
