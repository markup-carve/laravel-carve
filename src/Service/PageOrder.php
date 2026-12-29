<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;

/**
 * The headings and the raw HTML of a view in the order the page shows them. The notes stand together in number order, at
 * the end or where a directive places them, and a note without a mark is not on the page.
 *
 * @internal
 */
final class PageOrder
{
    /**
     * @var string
     */
    private const BODY = 'body';

    /**
     * Holds what the page does not show where it is defined.
     *
     * @var string
     */
    private const HIDDEN = 'hidden';

    private string $part = self::BODY;

    /**
     * The position of a heading, the source of raw HTML, or null for the place of the notes, by the body or note.
     *
     * @var array<string, list<string|int|null>>
     */
    private array $parts = [self::BODY => []];

    /**
     * The part of each note by its number.
     *
     * @var array<int, string>
     */
    private array $notes = [];

    /**
     * The definitions of the document and of the included files around the current node. A mark reads its own file first.
     *
     * @var list<array<string, \MarkupCarve\Carve\Ast\Node\Footnote>>
     */
    private array $scopes = [];

    private ?Directive $placing = null;

    /**
     * Starts a node, whose children follow before `leave()`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $at The position a heading gets in the list of headings.
     *
     * @return string The part to give back to `leave()`.
     */
    public function enter(Node $node, int $at): string
    {
        $part = $this->part;
        if ($node instanceof Heading) {
            $this->parts[$part][] = $at;
        } elseif ($node instanceof RawBlock || $node instanceof RawInline) {
            if ($node->format === 'html') {
                $this->parts[$part][] = $node->value;
            }
        } elseif ($node instanceof FootnoteRef) {
            $definition = $node->number === null ? null : $this->definition($node->key);
            if ($definition !== null) {
                $this->notes[$node->number] ??= $this->name($definition);
            }
        } elseif ($node instanceof Footnote || $node instanceof InlineFootnote) {
            $this->part = $this->name($node);
            if ($node instanceof InlineFootnote && $node->number !== null) {
                $this->notes[$node->number] ??= $this->part;
            }
        } elseif ($node instanceof SnippetDefinition || $node instanceof CitationDefinition) {
            $this->part = self::HIDDEN;
        } elseif ($node instanceof Document || $node instanceof IncludeNode) {
            $this->open($node);
        }

        return $part;
    }

    public function leave(Node $node, string $part): void
    {
        $this->part = $part;
        if ($node === $this->placing) {
            // The notes follow the content of the directive.
            $this->parts[$part][] = null;
        }
        if ($node instanceof Document || $node instanceof IncludeNode) {
            array_pop($this->scopes);
        }
    }

    /**
     * Whether the notes stand in the place of this directive.
     */
    public function places(Directive $directive): bool
    {
        return $directive === $this->placing;
    }

    /**
     * @return list<string|int> The position of a heading or the source of raw HTML.
     */
    public function entries(): array
    {
        ksort($this->notes);
        $notes = [];
        foreach ($this->notes as $name) {
            foreach ($this->parts[$name] ?? [] as $entry) {
                if ($entry !== null) {
                    $notes[] = $entry;
                }
            }
        }
        $entries = [];
        foreach ([...$this->parts[self::BODY], ...($this->placing === null ? [null] : [])] as $entry) {
            if ($entry !== null) {
                $entries[] = $entry;

                continue;
            }
            foreach ($notes as $note) {
                $entries[] = $note;
            }
        }

        return $entries;
    }

    /**
     * @return list<int> The positions of the headings outside the notes.
     */
    public function body(): array
    {
        return array_values(array_filter($this->parts[self::BODY], is_int(...)));
    }

    private function open(Document|IncludeNode $node): void
    {
        $scope = [];
        foreach ($node->children ?? [] as $child) {
            if ($child instanceof Footnote) {
                $scope[$child->key] ??= $child;
            } elseif ($node instanceof Document && $child instanceof Directive && $child->kind === DirectiveKind::Footnotes) {
                $this->placing ??= $child;
            }
        }
        $this->scopes[] = $scope;
    }

    private function definition(string $key): ?Footnote
    {
        for ($at = count($this->scopes) - 1; $at >= 0; $at--) {
            if (isset($this->scopes[$at][$key])) {
                return $this->scopes[$at][$key];
            }
        }

        return null;
    }

    private function name(Footnote|InlineFootnote $note): string
    {
        return 'note ' . spl_object_id($note);
    }
}
