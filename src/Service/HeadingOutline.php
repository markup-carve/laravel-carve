<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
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
 * references are the same in both. A heading the page does not name for certain (no id, or raw HTML with the same id) is
 * rendered on its own.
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
        $total = [];
        foreach ((new NodeWalker($this->view))->filter(Heading::class) as $heading) {
            if ($heading instanceof Heading) {
                $headings[] = $heading;
                $total[$this->id($heading)] = ($total[$this->id($heading)] ?? 0) + 1;
            }
        }
        $rendered = $this->rendered($html);
        $definitions = null;
        $next = [];
        $outline = [];
        foreach ($headings as $heading) {
            $id = $this->id($heading);
            $found = $rendered[$id] ?? [];
            if ($id !== '' && $found === []) {
                continue;
            }
            if ($id !== '' && count($found) === $total[$id]) {
                $position = $next[$id] = ($next[$id] ?? -1) + 1;
                $inner = $found[$position];
                $labels = $this->linkLabels($inner);
            } else {
                $definitions ??= $this->definitions($this->view);
                $page = Carve::render($this->view->withChildren([$heading, ...$definitions]), $this->single);
                $inner = $this->rendered($page)[$id][0] ?? null;
                $labels = [];
            }
            if ($inner === null) {
                continue;
            }
            $text = $this->text($heading, $labels);
            if (array_filter($labels) !== []) {
                // A link in raw HTML may have taken the place of a label.
                $labels = [];
                $text = $this->text($heading, $labels);
            }
            $outline[] = [
                'level' => $heading->level,
                'text' => trim($text),
                'html' => $inner,
                'id' => $id,
            ];
        }

        return $outline;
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
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER);
        $rendered = [];
        foreach ($matches as $match) {
            $id = preg_match('~\sid="([^"]*)"~', $match[3] . $match[5] . $match[1], $found) === 1 ? $this->decoded($found[1]) : '';
            $rendered[$id][] = $match[6];
        }

        return $rendered;
    }

    /**
     * The visible text of the links to a target on the same page, by target id and in order.
     *
     * @return array<string, list<string>>
     */
    private function linkLabels(string $html): array
    {
        preg_match_all('~(?=<a((?:' . self::ATTRIBUTE . ')*)>(.*?)</a>)~s', $html, $links, PREG_SET_ORDER);
        $labels = [];
        foreach ($links as [, $attributes, $label]) {
            if (preg_match('~\shref="#([^"]*)"~', $attributes, $target) === 1) {
                $labels[rawurldecode($this->decoded($target[1]))][] = $this->decoded(strip_tags($label));
            }
        }

        return $labels;
    }

    private function decoded(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * `Carve::plainText()` with the label a cross-reference shows and the punctuation the render writes.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, list<string>> $labels Each link of the heading takes the next label of its target.
     */
    private function text(Node $node, array &$labels): string
    {
        if ($node instanceof Xref) {
            return $this->label($node->key, $labels);
        }
        if ($node instanceof Link && str_starts_with($node->href ?? '', '#')) {
            $this->label(rawurldecode(substr($node->href ?? '', 1)), $labels);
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
            $text .= $this->text($child, $labels);
        }

        return $text;
    }

    /**
     * @param string $target
     * @param array<string, list<string>> $labels
     */
    private function label(string $target, array &$labels): string
    {
        if (!isset($labels[$target])) {
            return '';
        }

        return array_shift($labels[$target]) ?? '';
    }
}
