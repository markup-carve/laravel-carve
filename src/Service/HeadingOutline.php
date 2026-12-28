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
use MarkupCarve\Carve\Option\HeadingIds;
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
        $headings = $this->headingsIn($this->view, new NodeWalker($this->view));
        $targets = [];
        $total = [];
        foreach ($headings as $heading) {
            $targets[$this->id($heading)] ??= $this->text($heading, []);
            $pageId = $this->pageId($heading);
            $total[$pageId] = ($total[$pageId] ?? 0) + 1;
        }
        unset($targets['']);
        $rendered = $this->rendered($html);
        $unnamed = $this->unnamed($this->view, $headings, $targets, $html);
        $definitions = null;
        $next = [];
        $outline = [];
        foreach ($headings as $heading) {
            $id = $this->pageId($heading);
            $found = $rendered[$id] ?? [];
            if ($id !== '' && $found === []) {
                continue;
            }
            $times = 1;
            if (isset($unnamed[spl_object_id($heading)])) {
                $inner = $unnamed[spl_object_id($heading)];
            } elseif ($id !== '' && count($found) === $total[$id]) {
                $position = $next[$id] = ($next[$id] ?? -1) + 1;
                $inner = $found[$position]['html'];
            } elseif ($id !== '' && $total[$id] === 1 && !$this->single->rawHtml && count(array_unique(array_column($found, 'html'))) === 1) {
                // The renderer of an extension wrote the heading more than once.
                $inner = $found[0]['html'];
                $times = count($found);
            } else {
                $definitions ??= $this->definitions($this->view);
                $page = Carve::render($this->view->withChildren([$heading, ...$definitions]), $this->single);
                $inner = $this->rendered($page)[$id][0]['html'] ?? null;
            }
            if ($inner === null) {
                continue;
            }
            $entry = [
                'level' => $heading->level,
                'text' => trim($this->text($heading, $targets)),
                'html' => $inner,
                'id' => $id,
            ];
            array_push($outline, ...array_fill(0, $times, $entry));
        }

        return $outline;
    }

    /**
     * The inner HTML of the headings without an id, by object id. They stand on the page in document order, before the notes;
     * with another number of headings there, or with one inside an extension, whose renderer can add or leave out headings, a
     * heading is certain only if the page has its level and text as often as the view.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<string, string> $targets
     * @param string $html
     *
     * @return array<int, string>
     */
    private function unnamed(Document $view, array $headings, array $targets, string $html): array
    {
        $unnamed = [];
        foreach ($headings as $heading) {
            if ($this->pageId($heading) === '') {
                $unnamed[spl_object_id($heading)] = $heading;
            }
        }
        if ($unnamed === []) {
            return [];
        }
        $walker = new NodeWalker($view);
        $extended = false;
        foreach ($walker->all() as $node) {
            if ($node instanceof BlockExtension) {
                $extended = $extended || array_filter(
                    $this->headingsIn($node, $walker),
                    fn (Heading $heading): bool => $this->pageId($heading) === '',
                ) !== [];
            } elseif ($node instanceof Footnote) {
                foreach ($this->headingsIn($node, $walker) as $heading) {
                    unset($unnamed[spl_object_id($heading)]);
                }
            }
        }
        $notes = strrpos($html, '<section role="doc-endnotes"');
        $found = $this->rendered($notes === false ? $html : substr($html, 0, $notes))[''] ?? [];

        $unnamed = !$extended && count($found) === count($unnamed)
            ? array_combine(array_keys($unnamed), array_column($found, 'html'))
            : $this->sameText($unnamed, $targets, $found);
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<string, string> $targets
     * @param list<array{level: int, html: string}> $found
     *
     * @return array<int, string>
     */
    private function sameText(array $headings, array $targets, array $found): array
    {
        $onPage = [];
        foreach ($found as ['level' => $level, 'html' => $html]) {
            // The page adds note references and section numbers to the text.
            $text = (string)preg_replace('~<a [^>]*role="doc-noteref"[^>]*>.*?</a>|<span class="section-number">.*?</span>~s', '', $html);
            $onPage[$this->textKey($level, $this->decoded(strip_tags($text)))][] = $html;
        }
        $inView = [];
        foreach ($headings as $key => $heading) {
            $inView[$this->textKey($heading->level, $this->text($heading, $targets))][] = $key;
        }
        $same = [];
        foreach ($inView as $text => $keys) {
            if (count($onPage[$text] ?? []) === count($keys)) {
                $same += array_combine($keys, $onPage[$text]);
            }
        }

        return $same;
    }

    private function textKey(int $level, string $text): string
    {
        return $level . ' ' . trim((string)preg_replace('~\s+~', ' ', $text));
    }

    /**
     * The same for both copies of a heading in an extension node.
     */
    private function copyKey(Heading $heading): string
    {
        $id = $this->pageId($heading);

        return $id !== '' ? '#' . $id : $this->textKey($heading->level, $this->text($heading, []));
    }

    /**
     * The headings below a node in document order. An extension node holds its content in its slots and once more in its
     * fallback, and the page shows one of the two, so each heading counts once.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private function headingsIn(Node $node, NodeWalker $walker): array
    {
        if ($node instanceof BlockExtension && $node->fallback !== []) {
            $fallback = $this->headingsIn(new Document($node->fallback), $walker);
            $headings = $this->headingsIn($node->withFallback([]), $walker);
            if ($this->single->headingIds !== HeadingIds::Off) {
                // Only the content the page shows has its ids.
                $named = fn (Heading $heading): bool => $this->pageId($heading) !== '';
                $headings = array_values(array_filter($headings, $named));
                $fallback = array_values(array_filter($fallback, $named));
            }
            $left = [];
            foreach ($headings as $heading) {
                $key = $this->copyKey($heading);
                $left[$key] = ($left[$key] ?? 0) + 1;
            }
            $extra = [];
            foreach ($fallback as $heading) {
                $key = $this->copyKey($heading);
                if (($left[$key] ?? 0) > 0) {
                    $left[$key]--;
                } else {
                    $extra[] = $heading;
                }
            }
            if ($extra !== [] && array_sum($left) === 0) {
                // The slots hold a part of the fallback, which has all of it in document order.
                return $fallback;
            }

            return [...$headings, ...$extra];
        }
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
     * @return array<string, list<array{level: int, html: string}>>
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
            $level = $match[2] !== '' ? $match[2][1] : (preg_match('~\saria-level="(\d+)"~', $match[5], $found) === 1 ? $found[1] : 0);
            $rendered[$id][] = ['level' => (int)$level, 'html' => $match[6]];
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
