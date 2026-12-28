<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ViewTransform;
use MarkupCarve\Carve\Options;

/**
 * The headings of one page render. Register `extension()` first, so it sees the resolved view before other transforms add
 * numbers or links to a heading. The inner HTML of a heading is read from the page by its id, so notes, section numbers and
 * references are the same in both. A heading without an id is found by its position. One the page does not show for certain
 * is rendered on its own.
 *
 * @internal
 */
final class HeadingOutline implements ViewTransform
{
    /**
     * @var string
     */
    private const ATTRIBUTE = '\s[^\s"=>]+(?:="[^"]*")?';

    private ?Document $view = null;

    /**
     * @param \MarkupCarve\Carve\Options $single The options that render one heading of the view on its own.
     */
    public function __construct(private readonly Options $single)
    {
    }

    public function extension(): ExtensionDefinition
    {
        return new ExtensionDefinition('laravelCarve.outline', '1', documentTransform: $this);
    }

    public function transform(Document $view): Document
    {
        return $this->view = $view;
    }

    /**
     * @param string $html The page of the render.
     *
     * @return list<array{level: int, text: string, html: string, id: string}>
     */
    public function of(string $html): array
    {
        if ($this->view === null) {
            return [];
        }
        $headings = [];
        $targets = [];
        $total = [];
        foreach ((new NodeWalker($this->view))->filter(Heading::class) as $heading) {
            if ($heading instanceof Heading) {
                $headings[] = $heading;
                $id = $this->id($heading);
                $targets[$id] ??= $this->text($heading, []);
                $pageId = $this->pageId($heading);
                $total[$pageId] = ($total[$pageId] ?? 0) + 1;
            }
        }
        unset($targets['']);
        $rendered = $this->rendered($html);
        $unnamed = $this->unnamed($this->view, $headings, $html);
        $definitions = null;
        $next = [];
        $outline = [];
        foreach ($headings as $heading) {
            $id = $this->pageId($heading);
            $found = $rendered[$id] ?? [];
            if ($id !== '' && $found === []) {
                continue;
            }
            if (isset($unnamed[spl_object_id($heading)])) {
                $inner = $unnamed[spl_object_id($heading)];
            } elseif ($id !== '' && count($found) === $total[$id]) {
                $position = $next[$id] = ($next[$id] ?? -1) + 1;
                $inner = $found[$position];
            } else {
                $definitions ??= $this->definitions($this->view);
                $page = Carve::render($this->view->withChildren([$heading, ...$definitions]), $this->single);
                $inner = $this->rendered($page)[$id][0] ?? null;
            }
            if ($inner === null) {
                continue;
            }
            $outline[] = [
                'level' => $heading->level,
                'text' => trim($this->text($heading, $targets)),
                'html' => $inner,
                'id' => $id,
            ];
        }

        return $outline;
    }

    /**
     * The inner HTML of the headings without an id, by object id. They stand on the page in document order, before the notes;
     * without the same number of headings there, none is certain.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param string $html
     *
     * @return array<int, string>
     */
    private function unnamed(Document $view, array $headings, string $html): array
    {
        $unnamed = [];
        foreach ($headings as $heading) {
            if ($this->pageId($heading) === '') {
                $unnamed[spl_object_id($heading)] = true;
            }
        }
        if ($unnamed === []) {
            return [];
        }
        $walker = new NodeWalker($view);
        foreach ($walker->all() as $node) {
            if (!$node instanceof Footnote && !$node instanceof BlockExtension) {
                continue;
            }
            foreach ($this->headingsIn($node, $walker) as $heading) {
                if ($node instanceof BlockExtension && $this->pageId($heading) === '') {
                    // The view holds the content of an extension more than once, and a renderer can write its own headings.
                    return [];
                }
                unset($unnamed[spl_object_id($heading)]);
            }
        }
        $notes = strrpos($html, '<section role="doc-endnotes"');
        $found = $this->rendered($notes === false ? $html : substr($html, 0, $notes))[''] ?? [];

        if (count($found) !== count($unnamed)) {
            return [];
        }
        $unnamed = array_combine(array_keys($unnamed), $found);
        foreach ($this->single->rawHtml ? $headings : [] as $heading) {
            foreach ((new NodeWalker($heading))->all() as $node) {
                if ($node instanceof RawInline) {
                    // Raw HTML can end the heading early on the page.
                    unset($unnamed[spl_object_id($heading)]);
                }
            }
        }

        return $unnamed;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private function headingsIn(Node $node, NodeWalker $walker): array
    {
        $headings = [];
        foreach ($walker->children($node) as $child) {
            if ($child instanceof Heading) {
                $headings[] = $child;
            } else {
                array_push($headings, ...$this->headingsIn($child, $walker));
            }
        }

        return $headings;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function definitions(Document $view): array
    {
        return array_values(array_filter(
            $view->children,
            static fn (BlockContent $node): bool => $node instanceof LinkReferenceDefinition || $node instanceof Footnote
                || $node instanceof AbbreviationDef || $node instanceof CitationDefinition || $node instanceof SnippetDefinition,
        ));
    }

    private function id(Heading $heading): string
    {
        return $heading->attrs->id ?? $heading->generatedId ?? '';
    }

    private function pageId(Heading $heading): string
    {
        return ($heading->attrs->id ?? $heading->generatedId) === null ? '' : $this->single->idPrefix . $this->id($heading);
    }

    /**
     * The inner HTML of the page's headings by id, each list in page order. The lookahead keeps an unclosed raw heading from
     * hiding the next one.
     *
     * @return array<string, list<string>>
     */
    private function rendered(string $html): array
    {
        $attribute = self::ATTRIBUTE;
        // A section takes the id of its heading, and a level above 6 is a `<div role="heading">`.
        $pattern = "~(?=(?:<section((?:{$attribute})*)>\\s*)?<(?:(h[1-6])((?:{$attribute})*)|(div)((?:{$attribute})*?\\srole=\"heading\"(?:{$attribute})*))>(.*?)</(?:\\2|\\4)>)~s";
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $rendered = [];
        $seen = [];
        foreach ($matches as $groups) {
            // A heading in a section matches with it and once more on its own.
            $start = max($groups[2][1], $groups[4][1]);
            if (isset($seen[$start])) {
                continue;
            }
            $seen[$start] = true;
            $match = array_column($groups, 0);
            $id = preg_match('~\sid="([^"]*)"~', $match[3] . $match[5] . $match[1], $found) === 1 ? $this->decoded($found[1]) : '';
            $rendered[$id][] = $match[6];
        }

        return $rendered;
    }

    private function decoded(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * `Carve::plainText()` with the text of the heading a cross-reference names and the punctuation the render writes.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, string> $targets The texts by id, empty while they are collected.
     */
    private function text(Node $node, array $targets): string
    {
        if ($node instanceof Xref) {
            return $targets[$node->key] ?? '';
        }
        if ($node instanceof SmartPunctuation && !$this->single->smartTypography) {
            return $node->source;
        }
        $children = $node instanceof InlineFootnote || $node instanceof Ruby || $node instanceof InlineExtension
            ? []
            : (new NodeWalker($node))->children($node);
        if ($children === []) {
            return Carve::plainText($node);
        }
        $text = '';
        foreach ($children as $child) {
            $text .= $this->text($child, $targets);
        }

        return $text;
    }
}
