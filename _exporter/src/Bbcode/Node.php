<?php
/**
 * Bbcode\Node — node of the BBCode parser's AST tree.
 *
 * Types:
 *   root : root (children only)
 *   text : literal text (field $text)
 *   tag  : BBCode tag ($name + optional $attr + children)
 */

declare(strict_types=1);

namespace XFFM\Bbcode;

final class Node
{
    public const ROOT = 'root';
    public const TEXT = 'text';
    public const TAG = 'tag';

    public string $type;
    public string $name = '';
    public ?string $attr = null;
    public string $text = '';

    /**
     * Named attributes (XenForo 2 style): [tag attr="v" attr2="v2"].
     *
     * @var array<string,string>
     */
    public array $attrs = [];

    /**
     * Original literal text of the opening tag ([...]) for faithful reconstruction
     * (flattening unclosed tags, CODE blocks). Null for synthetic nodes.
     */
    public ?string $raw = null;

    /** @var array<int,Node> */
    public array $children = [];

    public function __construct(string $type)
    {
        $this->type = $type;
    }

    public static function root(): self
    {
        return new self(self::ROOT);
    }

    public static function text(string $text): self
    {
        $n = new self(self::TEXT);
        $n->text = $text;
        return $n;
    }

    /**
     * @param array<string,string> $attrs
     */
    public static function tag(string $name, ?string $attr = null, array $attrs = [], ?string $raw = null): self
    {
        $n = new self(self::TAG);
        $n->name = $name;
        $n->attr = $attr;
        $n->attrs = $attrs;
        $n->raw = $raw;
        return $n;
    }

    public function add(Node $child): void
    {
        $this->children[] = $child;
    }
}
