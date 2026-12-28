<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ViewTransform;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Options;

/**
 * The headings of one page render. Register `extension()` first, so it sees the resolved view before other transforms add
 * numbers or links to a heading. The inner HTML of a heading is read from the page by its id, so notes, section numbers and
 * references are the same in both. A heading without an id is found by its position. One the page does not show for certain
 * is rendered on its own.
 *
 * @phpstan-type PageHeading array{level: int, html: string, id: string, class: string, at: int}
 *
 * @internal
 */
final class HeadingOutline implements ViewTransform
{
    /**
     * @var string
     */
    private const ATTRIBUTE = '\s[^\s"=>]+(?:="[^"]*")?';

    /**
     * The nodes whose text on the page is their text in the view, for a link or cross-reference with a target.
     *
     * @var list<class-string<\MarkupCarve\Carve\Ast\Node>>
     */
    private const PLAIN = [
        Heading::class, Text::class, SoftBreak::class, NonBreakingSpace::class, Emphasis::class, Strong::class,
        Code::class, Span::class, Highlight::class, Underline::class, Strike::class, Link::class, Xref::class, FootnoteRef::class,
    ];

    /**
     * The classes of the titles that the renderers of the engine write as a heading.
     *
     * @var list<string>
     */
    private const TITLES = ['tabs-label', 'spoiler-title', 'code-group-label'];

    private ?Document $view = null;

    /**
     * The headings inside an extension node, by object id.
     *
     * @var array<int, true>
     */
    private array $inExtension = [];

    /**
     * The copy in the fallback of an extension node for a heading in its slots, by object id, when heading ids are off.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $copies = [];

    /**
     * The blocks that stand in no other block, by object id.
     *
     * @var array<int, true>|null
     */
    private ?array $top = null;

    /**
     * The headings rendered on their own, by object id.
     *
     * @var array<int, PageHeading|null>
     */
    private array $alone = [];

    /**
     * @var list<\MarkupCarve\Carve\Ast\BlockContent>|null
     */
    private ?array $definitions = null;

    /**
     * How often raw HTML of the document writes a heading, by `rawKey()`.
     *
     * @var array<string, int>|null
     */
    private ?array $raw = null;

    /**
     * Whether raw HTML of the document opens a heading that it does not close in the same node.
     */
    private bool $openRaw = false;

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
        [$this->copies, $this->top] = [[], null];
        [$this->inExtension, $this->alone, $this->definitions, $this->raw, $this->openRaw] = [[], [], null, null, false];
        $headings = $this->headingsIn($this->view, new NodeWalker($this->view));
        $targets = [];
        $named = [];
        foreach ($headings as $heading) {
            $targets[$this->id($heading)] ??= $this->text($heading, []);
            if ($this->pageId($heading) !== '') {
                $named[$this->pageId($heading)][spl_object_id($heading)] = $heading;
            }
        }
        unset($targets['']);
        $rendered = $this->rendered($html);
        $places = $this->unnamed($this->view, $headings, $targets, $html);
        foreach ($named as $id => $group) {
            $places += $this->named($this->view, $group, $targets, $rendered[$id] ?? []);
        }
        $written = array_fill_keys(array_column($rendered[''] ?? [], 'html'), true);
        $entries = [];
        $at = 0;
        $repeated = false;
        foreach ($headings as $heading) {
            $id = $this->pageId($heading);
            if ($id !== '' && !isset($rendered[$id])) {
                continue;
            }
            $shown = $places[spl_object_id($heading)] ?? [];
            if ($shown === []) {
                $own = $this->alone($this->view, $heading);
                $copy = $this->copies[spl_object_id($heading)] ?? null;
                if ($copy !== null && !isset($written[$own['html'] ?? ''])) {
                    // Without a renderer the page shows the fallback, where an extension node in the heading can differ.
                    $other = $this->alone($this->view, $copy);
                    if (isset($written[$other['html'] ?? ''])) {
                        [$heading, $own] = [$copy, $other];
                    }
                }
                $shown = $own === null ? [] : [['at' => $at] + $own];
            }
            $repeated = $repeated || count($shown) > 1;
            foreach ($shown as ['level' => $level, 'html' => $inner, 'at' => $at]) {
                $entries[] = [
                    $at, [
                        'level' => $level ?: $heading->level,
                        'text' => trim($this->text($heading, $targets)),
                        'html' => $inner,
                        'id' => $id,
                    ],
                ];
            }
        }
        if ($repeated) {
            usort($entries, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        }

        return array_column($entries, 1);
    }

    /**
     * @return PageHeading|null
     */
    private function alone(Document $view, Heading $heading): ?array
    {
        $key = spl_object_id($heading);
        if (!array_key_exists($key, $this->alone)) {
            $this->definitions ??= $this->definitions($view);
            // An extension such as `heading_numbers` treats only a heading outside of other blocks as one of a section.
            $this->top ??= array_fill_keys(array_map(spl_object_id(...), $view->children), true);
            $block = isset($this->top[$key]) ? $heading : new BlockQuote([$heading]);
            $page = Carve::render($view->withChildren([$block, ...$this->definitions]), $this->single);
            $this->alone[$key] = $this->rendered($page)[$this->pageId($heading)][0] ?? null;
        }

        return $this->alone[$key];
    }

    /**
     * The places on the page of the headings that share an id, by object id. The renderer of an extension can write a heading
     * more than once.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<string, string> $targets
     * @param list<PageHeading> $found
     *
     * @return array<int, list<PageHeading>>
     */
    private function named(Document $view, array $headings, array $targets, array $found): array
    {
        $extended = array_intersect_key($headings, $this->inExtension) !== [];
        if (count($found) === count($headings)) {
            // A renderer can write the headings in another order, which their text tells if the view has it for all of them.
            $places = $extended && count($headings) > 1 && $this->arePlain($headings, $targets) ? $this->sameText($view, $headings, $targets, $found, false) : [];

            return array_sum(array_map(count(...), $places)) === count($found)
                ? $places
                : array_combine(array_keys($headings), array_map(static fn (array $place): array => [$place], $found));
        }
        if (!$extended) {
            return [];
        }
        $texts = array_unique(array_map(fn (array $place): string => $this->bare($place['html']), $found));
        if (count($headings) === 1 && count($texts) === 1 && !$this->single->rawHtml) {
            return [array_key_first($headings) => $found];
        }

        return $this->sameText($view, $headings, $targets, $found);
    }

    /**
     * The places on the page of the headings without an id, by object id. They stand on the page in document order, before the notes;
     * with another number of headings there, or with one inside an extension, whose renderer can add or leave out headings, a
     * heading is certain only if the page has its level and text as often as the view.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<string, string> $targets
     * @param string $html
     *
     * @return array<int, list<PageHeading>>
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
        foreach ($walker->all() as $node) {
            if ($node instanceof Footnote) {
                foreach ($this->headingsIn($node, $walker) as $heading) {
                    unset($unnamed[spl_object_id($heading)]);
                }
            }
        }
        $notes = strrpos($html, '<section role="doc-endnotes"');
        $found = $this->rendered($notes === false ? $html : substr($html, 0, $notes))[''] ?? [];

        if (count($found) === count($unnamed) && array_intersect_key($unnamed, $this->inExtension) === []) {
            $places = array_combine(array_keys($unnamed), array_map(static fn (array $place): array => [$place], $found));
        } else {
            $places = $this->sameText($view, $unnamed, $targets, $found);
        }
        foreach ($this->single->rawHtml ? $headings : [] as $heading) {
            foreach ((new NodeWalker($heading))->all() as $node) {
                if ($node instanceof RawInline) {
                    // Raw HTML can end the heading early on the page.
                    unset($places[spl_object_id($heading)]);
                }
            }
        }

        return $places;
    }

    /**
     * The places of the headings whose level and text the page has as often, or more often for one inside an extension.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<string, string> $targets
     * @param list<PageHeading> $found
     * @param bool $renders Render a heading on its own where its text in the view is not its text on the page.
     *
     * @return array<int, list<PageHeading>>
     */
    private function sameText(Document $view, array $headings, array $targets, array $found, bool $renders = true): array
    {
        $written = array_map(static fn (Heading $heading): string => implode(' ', $heading->attrs->classes ?? []), $headings);
        $titles = array_diff(self::TITLES, $written);
        $kept = $this->withoutRaw($view, $found);
        if ($this->openRaw) {
            // The page has a heading of raw HTML and text of the document, which cannot be told from one of the document.
            return [];
        }
        $unsure = [];
        foreach (count($kept) < count($found) ? $kept : [] as $place) {
            if (isset($this->raw[$this->rawKey($place)])) {
                // One heading of the document and one of raw HTML are the same, so which of the two is left is a guess.
                $unsure[$this->pageKey($place['level'], $place['html'])] = true;
            }
        }
        $dropped = [];
        $onPage = [];
        foreach ($kept as $place) {
            if (in_array($place['class'], $titles, true)) {
                $dropped[$this->pageKey($place['level'], $place['html'])][] = $this->bare($place['html']);

                continue;
            }
            $onPage[$this->pageKey($place['level'], $place['html'])][] = $place;
        }
        $inView = [];
        foreach ($headings as $key => $heading) {
            $text = $this->isPlain($heading, $targets) ? $this->textKey($heading->level, $this->text($heading, $targets)) : null;
            if ($text === null || !isset($onPage[$text])) {
                if (!$renders) {
                    continue;
                }
                $text = $this->pageKey($heading->level, $this->alone($view, $heading)['html'] ?? '');
            }
            $inView[$text][] = $key;
        }
        $same = [];
        foreach ($inView as $text => $keys) {
            $places = $onPage[$text] ?? [];
            if (array_diff($dropped[$text] ?? [], array_map(fn (array $place): string => $this->bare($place['html']), $places)) !== []) {
                // A later transform can give a heading the class of a title.
                continue;
            }
            if (isset($unsure[$text]) && count(array_unique(array_column($places, 'html'))) > 1) {
                continue;
            }
            $repeats = array_intersect_key(array_flip($keys), $this->inExtension) !== [];
            $looks = array_unique(array_map(fn (array $place): string => $place['class'] . '>' . $this->bare($place['html']), $places));
            if ($repeats && $renders && count($places) > count($keys) && count($looks) > 1) {
                // Another renderer can write its own titles, with other HTML or with a class.
                $alone = array_map(fn (int $key): ?array => $this->alone($view, $headings[$key]), $keys);
                $own = array_map(fn (?array $place): string => $this->bare($place['html'] ?? ''), $alone);
                $copies = array_filter($places, fn (array $place): bool => in_array($this->bare($place['html']), $own, true));
                $places = count($copies) >= count($keys) ? array_values($copies) : $places;
                $classes = array_map(static fn (?array $place): string => $place['class'] ?? '', $alone);
                $alike = array_filter($places, static fn (array $place): bool => in_array($place['class'], $classes, true));
                $places = count($alike) >= count($keys) ? array_values($alike) : $places;
            }
            if (count($places) < count($keys) || count($places) > count($keys) && !$repeats) {
                continue;
            }
            if ($renders && count($places) === count($keys) && !$this->isOwn($view, $headings, $keys, $written, $places)) {
                continue;
            }
            foreach ($places as $position => $place) {
                $same[$keys[$position % count($keys)]][] = $place;
            }
        }

        return $same;
    }

    /**
     * The inner HTML of a heading with a mark for each note reference and section number, which differ on a page of its own.
     */
    private function unnumbered(string $html): string
    {
        return (string)preg_replace(
            ['~<a [^>]*role="doc-noteref"[^>]*>.*?</a>~s', '~<span class="section-number">.*?</span>~s'],
            ['<sup>', '<span>'],
            $html,
        );
    }

    /**
     * Whether places with a class that the view does not have hold the headings and not titles of a renderer.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param list<int> $keys
     * @param array<int, string> $written The classes in the view.
     * @param list<PageHeading> $places
     */
    private function isOwn(Document $view, array $headings, array $keys, array $written, array $places): bool
    {
        // The shipped renderers write titles as headings in static mode only, and a configured title can have any class.
        $static = $this->single->mode === RenderMode::Static;
        foreach ($places as $position => ['class' => $class, 'html' => $html]) {
            $key = $keys[$position];
            if (!$static && ($class === '' || $class === $written[$key])) {
                continue;
            }
            if ($this->unnumbered($this->alone($view, $headings[$key])['html'] ?? '') !== $this->unnumbered($html)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The places without the headings that raw HTML of the document writes.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param list<PageHeading> $places
     *
     * @return list<PageHeading>
     */
    private function withoutRaw(Document $view, array $places): array
    {
        $this->raw ??= $this->single->rawHtml ? $this->rawIn($view, new NodeWalker($view)) : [];
        $kept = [];
        $raw = $this->raw;
        foreach ($places as $place) {
            $key = $this->rawKey($place);
            if (($raw[$key] ?? 0) > 0) {
                $raw[$key]--;
            } else {
                $kept[] = $place;
            }
        }

        return $kept;
    }

    /**
     * How often raw HTML below a node writes a heading; an extension node holds each one twice.
     *
     * @return array<string, int>
     */
    private function rawIn(Node $node, NodeWalker $walker): array
    {
        $raw = [];
        if ($node instanceof RawBlock || $node instanceof RawInline) {
            $value = (string)preg_replace('~<!--.*?-->~s', '', $node->value);
            $this->openRaw = $this->openRaw || preg_match_all('~<h[1-6][\s>]~i', $value) !== preg_match_all('~</h[1-6]\s*>~i', $value)
                || preg_match('~<div\s[^>]*role="heading"~', $value) === 1 && !str_contains($value, '</div>');
            foreach ($this->rendered($node->value) as $places) {
                foreach ($places as $place) {
                    $raw[$this->rawKey($place)] = ($raw[$this->rawKey($place)] ?? 0) + 1;
                }
            }

            return $raw;
        }
        $fallback = [];
        if ($node instanceof BlockExtension) {
            $fallback = $this->rawIn(new Document($node->fallback), $walker);
            $node = $node->withFallback([]);
        }
        foreach ($walker->children($node) as $child) {
            foreach ($this->rawIn($child, $walker) as $key => $count) {
                $raw[$key] = ($raw[$key] ?? 0) + $count;
            }
        }
        foreach ($fallback as $key => $count) {
            $raw[$key] = max($raw[$key] ?? 0, $count);
        }

        return $raw;
    }

    /**
     * @param array{level: int, html: string, id: string, class: string, at: int} $place
     *
     * @return string
     */
    private function rawKey(array $place): string
    {
        return $place['level'] . ' ' . $place['id'] . "\0" . $place['html'];
    }

    /**
     * The key of a heading on the page, as `textKey()` gives it for one of the view.
     */
    private function pageKey(int $level, string $html): string
    {
        return $this->textKey($level, $this->decoded(strip_tags($this->bare($html), '<img>')));
    }

    /**
     * The inner HTML of a heading without its note references, resolved or not, and its section number.
     */
    private function bare(string $html): string
    {
        $added = '~<a [^>]*role="doc-noteref"[^>]*>.*?</a>|<span class="section-number">.*?</span>|\[\^[^\[\]]*\]~s';

        return trim((string)preg_replace($added, '', $html));
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<string, string> $targets
     */
    private function arePlain(array $headings, array $targets): bool
    {
        foreach ($headings as $heading) {
            if (!$this->isPlain($heading, $targets)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the text of the heading in the view is its text on the page.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Heading $heading
     * @param array<string, string> $targets
     */
    private function isPlain(Heading $heading, array $targets): bool
    {
        foreach ((new NodeWalker($heading))->all() as $node) {
            $unresolved = $node instanceof Link && $node->href === null || $node instanceof Xref && !isset($targets[$node->key]);
            if ($unresolved || !in_array($node::class, self::PLAIN, true)) {
                return false;
            }
        }

        return true;
    }

    private function textKey(int $level, string $text): string
    {
        // The fallback of an extension keeps the source of a note reference where the renderer writes the slots.
        $text = (string)preg_replace('~\[\^[^\[\]]*\]~', '', $text);

        return $level . ' ' . trim((string)preg_replace('~\s+~', ' ', $text));
    }

    /**
     * The same for both copies of a heading in an extension node.
     */
    private function copyKey(Heading $heading): string
    {
        $id = $this->pageId($heading);

        return $id !== '' ? '#' . $id : $this->textKey(0, $this->text($heading, []));
    }

    /**
     * The headings below a node in document order. An extension node holds its content in its slots and once more in its
     * fallback, and the page shows one of the two, so each heading counts once.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private function headingsIn(Node $node, NodeWalker $walker): array
    {
        if ($node instanceof BlockExtension) {
            $fallback = $this->headingsIn(new Document($node->fallback), $walker);
            $headings = $this->headingsBelow($node->withFallback([]), $walker);
            if ($this->single->headingIds !== HeadingIds::Off) {
                // Only the content the page shows has its ids.
                $named = static fn (Heading $heading): bool => ($heading->attrs->id ?? $heading->generatedId) !== null;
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
            if ($this->single->headingIds === HeadingIds::Off && count($fallback) === count($headings)) {
                // The text of an extension node in a heading can differ between the two.
                [$left, $extra] = [[], []];
                foreach ($headings as $position => $heading) {
                    $this->copies[spl_object_id($heading)] ??= $fallback[$position];
                }
            }
            $levels = static fn (array $list): int => array_sum(array_map(static fn (Heading $heading): int => $heading->level, $list));
            if (array_sum($left) === 0 && ($extra !== [] || $levels($fallback) > $levels($headings))) {
                // The slots hold a part of the fallback, which has all of it in document order, or a heading shift has moved
                // only the copy the page shows.
                $headings = $fallback;
                $extra = [];
            }
            array_push($headings, ...$extra);
            foreach ($headings as $heading) {
                $this->inExtension[spl_object_id($heading)] = true;
            }

            return $headings;
        }

        return $this->headingsBelow($node, $walker);
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private function headingsBelow(Node $node, NodeWalker $walker): array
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
     * @return array<string, list<PageHeading>>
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
            $class = preg_match('~\sclass="([^"]*)"~', $match[3] . $match[5], $found) === 1 ? $this->decoded($found[1]) : '';
            $rendered[$id][] = ['level' => (int)$level, 'html' => $match[6], 'id' => $id, 'class' => $class, 'at' => $start];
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
