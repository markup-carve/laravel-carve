<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;
use MarkupCarve\Carve\Extension\ViewTransform;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Options;
use ReflectionFunction;
use ReflectionObject;

/**
 * The headings of one page render. Register `extension()` first, so it sees the resolved view before other transforms add
 * numbers or links to a heading. The inner HTML of a heading is read from the page by its id, so notes, section numbers and
 * references are the same in both. A heading without an id, or with one that raw HTML repeats, is found by its position. One
 * the page does not show for certain is rendered on its own.
 *
 * @internal
 */
final class HeadingOutline implements ViewTransform
{
    /**
     * @var string
     */
    private const ATTRIBUTE = '\s[^\s"=<>]+(?:="[^"]*")?';

    /**
     * The headings the standard renderers write for a title in a static render, by the class of the section they open.
     *
     * @var array<string, string>
     */
    private const LABELS = [
        'tabs-panel' => ' class="tabs-label"',
        'spoiler-revealed' => ' class="spoiler-title"',
        'code-group-panel' => ' class="code-group-label"',
    ];

    private ?Document $view = null;

    /**
     * The extensions a renderer writes from their slots, true for a renderer of the host.
     *
     * @var array<string, bool>
     */
    private array $renderers = [];

    /**
     * @param \MarkupCarve\Carve\Options $single The options that render one heading of the view on its own.
     */
    public function __construct(private readonly Options $single)
    {
        foreach ($single->extensions as $extension) {
            $renderer = $single->renderers->byName[$extension->name] ?? null;
            $own = $single->mode === RenderMode::Static ? $extension->buildTimeRenderer : $extension->renderer;
            if ($renderer !== null || $own !== null) {
                $standard = $renderer === null ? $this->isStandard($own) : $renderer instanceof StandardRenderer;
                $this->renderers[$extension->name . ' ' . $extension->version] = !$standard;
            } elseif ($extension->parent !== null) {
                // The renderer of the parent reads its slots.
                $this->renderers[$extension->name . ' ' . $extension->version] = false;
            }
        }
    }

    /**
     * Whether the engine defines the renderer. A definition keeps its `carve.` name when the host replaces its renderer.
     */
    private function isStandard(?object $renderer): bool
    {
        while ($renderer instanceof TrustedRawRenderer || $renderer instanceof ClosureRenderer) {
            $renderer = $renderer instanceof TrustedRawRenderer ? $renderer->renderer : $this->callback($renderer);
        }
        if (!$renderer instanceof Closure) {
            return $renderer !== null && $this->isEngineClass($renderer::class);
        }
        $function = new ReflectionFunction($renderer);
        $object = $function->getClosureThis();
        if ($object instanceof NodeRenderer) {
            return $this->isStandard($object);
        }

        return $this->isEngineClass($function->getClosureScopeClass()?->getName() ?? '');
    }

    /**
     * PHP names an anonymous class of the host after the engine interface it implements.
     */
    private function isEngineClass(string $class): bool
    {
        return str_starts_with($class, 'MarkupCarve\\Carve\\') && !str_contains($class, '@anonymous');
    }

    /**
     * The closure of a renderer, which the engine keeps private.
     */
    private function callback(ClosureRenderer $renderer): ?Closure
    {
        foreach ((new ReflectionObject($renderer))->getProperties() as $property) {
            $value = $property->getValue($renderer);
            if ($value instanceof Closure) {
                return $value;
            }
        }

        return null;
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
        $view = $this->view;
        if ($view === null) {
            return [];
        }
        $headings = [];
        $uncertain = [];
        $order = new PageOrder();
        $this->collect($view, new NodeWalker($view), null, $headings, $uncertain, $order);
        $targets = [];
        $total = [];
        $movable = [];
        $sharing = [];
        foreach ($headings as $at => $heading) {
            $id = $this->id($heading);
            $targets[$id] ??= $this->text($heading, []);
            $pageId = $this->pageId($heading);
            $total[$pageId] = ($total[$pageId] ?? 0) + 1;
            $movable[$pageId] = ($movable[$pageId] ?? 0) + (isset($uncertain[$at]) ? 1 : 0);
            $sharing[$pageId][] = $heading;
        }
        unset($targets['']);
        $rendered = $this->rendered($html);
        $placed = null;
        $definitions = null;
        $next = [];
        $matched = [];
        $outline = [];
        foreach ($headings as $at => $heading) {
            $id = $this->pageId($heading);
            $found = $rendered[$id] ?? [];
            if ($id !== '' && $found === []) {
                continue;
            }
            if ($id !== '' && count($found) === $total[$id]) {
                $position = $next[$id] = ($next[$id] ?? -1) + 1;
                if ($movable[$id] > 1) {
                    // A renderer of the host can swap headings that share an id.
                    $matched[$id] ??= $this->matched($sharing[$id], $targets, $found);
                    $position = $matched[$id][$position] ?? $position;
                }
                $inner = $found[$position];
            } else {
                $placed ??= $this->placed($headings, $uncertain, $order, $html) ?: $this->counted($headings, $uncertain, $order, $html);
                if (array_key_exists($at, $placed)) {
                    $inner = $placed[$at];
                } else {
                    $definitions ??= $this->definitions($view);
                    $page = Carve::render($view->withChildren([$heading, ...$definitions]), $this->single);
                    $inner = $this->rendered($page)[$id][0] ?? null;
                }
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
     * The place on the page of each heading that shares an id, by its text without note marks. Empty unless every heading
     * has a place of its own: a heading with an image or math reads differently on the page.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<string, string> $targets
     * @param list<string> $found
     *
     * @return list<int>
     */
    private function matched(array $headings, array $targets, array $found): array
    {
        $places = [];
        foreach ($found as $position => $html) {
            $html = (string)preg_replace('~<a [^<>]*role="doc-noteref"[^<>]*>.*?</a>~s', '', $html);
            $places[$this->comparable($this->decoded((string)preg_replace('~<[^<>]*>~', '', $html)))][] = $position;
        }
        $next = [];
        $matched = [];
        foreach ($headings as $heading) {
            $key = $this->comparable($this->text($heading, $targets));
            $nth = $next[$key] = ($next[$key] ?? -1) + 1;
            if (!isset($places[$key][$nth])) {
                return [];
            }
            $matched[] = $places[$key][$nth];
        }

        return $matched;
    }

    /**
     * A text without whitespace and quotes, whose glyphs an extension can change.
     */
    private function comparable(string $text): string
    {
        return (string)preg_replace('~[\s"\'\p{Pi}\p{Pf}\x{201A}\x{201E}]+~u', '', $text);
    }

    /**
     * The headings below a node in page order. An extension holds its content twice, in its slots and in its fallback, and
     * the page shows the slots only when a renderer writes it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeWalker $walker
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension|null $inside The extension with a renderer of the host that holds
     *   the node.
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<int, \MarkupCarve\Carve\Ast\Node\BlockExtension> $uncertain The holder of a heading by the position of
     *   the heading in the list.
     * @param \MarkupCarve\LaravelCarve\Service\PageOrder $order
     */
    private function collect(Node $node, NodeWalker $walker, ?BlockExtension $inside, array &$headings, array &$uncertain, PageOrder $order): void
    {
        $part = $order->enter($node, count($headings));
        if ($node instanceof Heading) {
            if ($inside !== null) {
                $uncertain[count($headings)] = $inside;
            }
            $headings[] = $node;
        }
        $children = null;
        $host = null;
        $start = count($headings);
        if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
            $host = $this->renderers[$node->name . ' ' . $node->version] ?? null;
            if ($host === null) {
                $children = $node->fallback;
            } else {
                $inside = $host && $node instanceof BlockExtension ? $node : $inside;
                $children = $walker->children($node->withFallback([]));
                if ($host === false && $node->name === 'carve.tabs' && $this->single->mode !== RenderMode::Static) {
                    $children = $this->tabs($children);
                }
            }
        }
        foreach ($children ?? $this->shown($node, $walker, $order) as $child) {
            if ($child instanceof Node) {
                $this->collect($child, $walker, $inside, $headings, $uncertain, $order);
            }
        }
        if ($host !== null && $node instanceof BlockExtension) {
            $this->collectFallback($node, $walker, $host, $start, $headings, $uncertain);
        }
        $order->leave($node, $part);
    }

    /**
     * The titles of all tabs, then the tabs without them: the controls stand before the first panel on the page.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $tabs
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function tabs(array $tabs): array
    {
        $titles = [];
        $panels = [];
        foreach ($tabs as $tab) {
            $slots = $tab instanceof BlockExtension ? $tab->slots->items ?? [] : [];
            array_push($titles, ...$slots['title'] ?? []);
            $panels[] = $tab instanceof BlockExtension ? $tab->withSlots(new NodeSlots(['title' => []] + $slots)) : $tab;
        }

        return [...$titles, ...$panels];
    }

    /**
     * The children in page order: the walker visits a title or the caption of a table last, and the page shows it first.
     * The directive that places the notes shows its title after its content, as the title of the notes.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function shown(Node $node, NodeWalker $walker, PageOrder $order): array
    {
        $children = $walker->children($node);
        $first = match (true) {
            $node instanceof Admonition, $node instanceof Div => $node->title ?? [],
            $node instanceof Directive => $order->places($node) ? [] : $node->title ?? [],
            $node instanceof Table => $node->caption === null ? [] : [$node->caption],
            default => [],
        };
        if ($first === []) {
            return $children;
        }

        $ids = array_flip(array_map(spl_object_id(...), $first));
        $lead = array_filter($children, static fn (Node $child): bool => isset($ids[spl_object_id($child)]));

        return [...array_values($lead), ...array_values(array_diff_key($children, $lead))];
    }

    /**
     * Completes the headings of the slots from the fallback. The engine leaves a heading without its id in the slots when it
     * is in an extension that no renderer writes. A renderer of the host can write headings that only the fallback holds.
     *
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension $node
     * @param \MarkupCarve\Carve\Ast\NodeWalker $walker
     * @param bool $host Whether a renderer of the host writes the extension.
     * @param int $start The position of the first heading of the slots.
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<int, \MarkupCarve\Carve\Ast\Node\BlockExtension> $uncertain
     */
    private function collectFallback(BlockExtension $node, NodeWalker $walker, bool $host, int $start, array &$headings, array &$uncertain): void
    {
        $slots = array_slice($headings, $start);
        $unnamed = array_filter($slots, fn (Heading $heading): bool => $this->id($heading) === '');
        if (!$host && ($unnamed === [] || $this->single->headingIds === HeadingIds::Off)) {
            return;
        }
        $fallback = [];
        $ignored = [];
        $order = new PageOrder();
        foreach ($node->fallback as $child) {
            if ($child instanceof Node) {
                $this->collect($child, $walker, $node, $fallback, $ignored, $order);
            }
        }
        $listed = [];
        foreach (array_diff_key($slots, $unnamed) as $heading) {
            $listed[$this->id($heading) . ' ' . $this->key($heading)] = true;
        }
        $slotsByKey = [];
        foreach ($unnamed as $at => $heading) {
            $slotsByKey[$this->key($heading)][] = $start + $at;
        }
        $next = [];
        $named = [];
        foreach ($fallback as $heading) {
            $key = $this->key($heading);
            if (isset($listed[$this->id($heading) . ' ' . $key])) {
                continue;
            }
            $position = $next[$key] = ($next[$key] ?? -1) + 1;
            if (isset($slotsByKey[$key][$position])) {
                $named[$slotsByKey[$key][$position]] = $heading;
            } elseif ($host) {
                $uncertain[count($headings)] = $node;
                $headings[] = $heading;
            }
        }
        $headings = array_values(array_replace($headings, $named));
    }

    private function key(Heading $heading): string
    {
        return $heading->level . ' ' . $this->text($heading, []);
    }

    /**
     * The inner HTML of the headings by their position in the list, null for one the page does not show. Every opening tag
     * on the page has to belong to a heading or to raw HTML in the order of the view; otherwise no heading is certain. A
     * profile can escape raw HTML, which then has no tags there.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<int, \MarkupCarve\Carve\Ast\Node\BlockExtension> $uncertain
     * @param \MarkupCarve\LaravelCarve\Service\PageOrder $order
     * @param string $html
     *
     * @return array<int, string|null>
     */
    private function placed(array $headings, array $uncertain, PageOrder $order, string $html): array
    {
        $skipped = [];
        foreach (array_keys($uncertain) as $at) {
            $id = $this->pageId($headings[$at]);
            if ($id === '') {
                // A renderer of the host can leave out headings and write its own.
                return [];
            }
            $skipped[$id] = true;
        }
        $skipLabels = $this->single->mode === RenderMode::Static;
        $page = [];
        foreach ($this->openings($html, $skipLabels) as $opening) {
            if (!isset($skipped[$opening['id']])) {
                $page[] = $opening;
            }
        }
        $placed = array_fill_keys(array_keys($headings), null);
        $next = 0;
        foreach ($order->entries() as $entry) {
            if (is_string($entry)) {
                $raw = $this->single->rawHtml ? $this->openings($entry, $skipLabels) : [];
                if ($raw === []) {
                    continue;
                }
                $start = ($page[$next]['start'] ?? -1) - $raw[0]['start'];
                $entry = rtrim($entry);
                if ($start >= 0 && substr_compare($html, $entry, $start, strlen($entry)) === 0) {
                    $next += count($raw);
                }

                continue;
            }
            $id = $this->pageId($headings[$entry]);
            if (isset($skipped[$id])) {
                continue;
            }
            $opening = $page[$next++] ?? null;
            $level = $headings[$entry]->level;
            if ($opening === null || $opening['tag'] !== ($level > 6 ? 'div' : 'h' . $level) || ($id !== '' && $opening['id'] !== $id)) {
                return [];
            }
            $end = strpos($html, '</' . $opening['tag'] . '>', $opening['end']);
            if ($end === false) {
                return [];
            }
            $inner = substr($html, $opening['end'], $end - $opening['end']);
            $swallows = isset($page[$next]) && $page[$next]['start'] < $end && !$this->hasRaw($headings[$entry]);
            if ($swallows || !$this->holds($inner, $headings[$entry])) {
                return [];
            }
            $placed[$entry] = $inner;
        }

        return $next === count($page) ? array_filter(
            $placed,
            fn (int $at): bool => !isset($skipped[$this->pageId($headings[$at])]),
            ARRAY_FILTER_USE_KEY,
        ) : [];
    }

    /**
     * Whether the HTML has the authored text of a heading in its order, whitespace and quotes aside. Raw HTML can end the heading
     * early on the page, so the text after its closing tag does not count. A heading without any text is not certain.
     */
    private function holds(string $html, Heading $heading): bool
    {
        $plain = fn (string $text): string => (string)preg_replace('~\s+~u', '', $text);
        $page = $plain($this->decoded((string)preg_replace('~<[^<>]*>~', '', $html)));
        $at = 0;
        $compared = false;
        $walker = new NodeWalker($heading);
        $nodes = array_reverse($walker->children($heading));
        while ($nodes !== []) {
            $node = array_pop($nodes);
            if ($node instanceof RawInline) {
                if (preg_match('~</(?:h[1-6]|div)~', $node->value) === 1) {
                    return $compared;
                }
            } elseif ($node instanceof Text || $node instanceof Code || $node instanceof Math || ($node instanceof SmartPunctuation && !$this->isQuote($node))) {
                $text = $plain($node instanceof SmartPunctuation ? $this->text($node, []) : $node->value);
                $compared = $compared || $text !== '';
                $found = strpos($page, $text, $at);
                if ($found === false) {
                    return false;
                }
                $at = $found + strlen($text);
            } elseif (!$node instanceof InlineFootnote && !$node instanceof InlineExtension && !$node instanceof Image) {
                array_push($nodes, ...array_reverse($walker->children($node)));
            }
        }

        return $compared;
    }

    /**
     * The inner HTML of the headings without an id outside the notes, by their position in the list, when the page has as
     * many before its notes. This holds as well when a transform of the host changes levels or a note is not written.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<int, \MarkupCarve\Carve\Ast\Node\BlockExtension> $uncertain
     * @param \MarkupCarve\LaravelCarve\Service\PageOrder $order
     * @param string $html
     *
     * @return array<int, string>
     */
    private function counted(array $headings, array $uncertain, PageOrder $order, string $html): array
    {
        $unnamed = fn (int $at): bool => $this->pageId($headings[$at]) === '';
        if (array_filter(array_keys($uncertain), $unnamed) !== []) {
            return [];
        }
        $positions = array_values(array_filter($order->body(), $unnamed));
        $notes = strrpos($html, '<section role="doc-endnotes"');
        $found = $this->rendered($notes === false ? $html : substr($html, 0, $notes), $this->single->mode === RenderMode::Static)[''] ?? [];

        if (count($found) !== count($positions)) {
            return [];
        }
        $counted = array_combine($positions, $found);
        $raw = [];
        $held = true;
        foreach ($this->single->rawHtml ? $counted : [] as $at => $inner) {
            $held = $held && $this->holds($inner, $headings[$at]);
            if ($this->hasRaw($headings[$at])) {
                $raw[$at] = true;
            }
        }
        if (!$held) {
            // Raw HTML can hide a heading and add another one, and the text of one heading can be a part of another.
            return array_diff_key($counted, $raw);
        }

        return $counted;
    }

    /**
     * A later transform can write a quote or an apostrophe with the glyph of another locale.
     */
    private function isQuote(SmartPunctuation $node): bool
    {
        return in_array($node->kind, [
            SmartPunctuationKind::LeftDoubleQuote,
            SmartPunctuationKind::LeftSingleQuote,
            SmartPunctuationKind::RightDoubleQuote,
            SmartPunctuationKind::RightSingleQuote,
            SmartPunctuationKind::Apostrophe,
        ], true);
    }

    private function hasRaw(Heading $heading): bool
    {
        foreach ((new NodeWalker($heading))->all() as $node) {
            if ($node instanceof RawInline) {
                return true;
            }
        }

        return false;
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
     * The inner HTML of the page's headings by id, each list in page order.
     *
     * @param string $html
     * @param bool $skipLabels See `openings()`.
     *
     * @return array<string, list<string>>
     */
    private function rendered(string $html, bool $skipLabels = false): array
    {
        $rendered = [];
        $ends = [];
        foreach ($this->openings($html, $skipLabels) as ['tag' => $tag, 'id' => $id, 'end' => $start]) {
            // Unclosed raw headings share the next closing tag, so it is searched once.
            if (($ends[$tag] ?? -1) !== false && ($ends[$tag] ?? -1) < $start) {
                $ends[$tag] = strpos($html, "</{$tag}>", $start);
            }
            if ($ends[$tag] !== false) {
                $rendered[$id][] = substr($html, $start, $ends[$tag] - $start);
            }
        }

        return $rendered;
    }

    /**
     * The opening tags of the headings in page order. The lookahead keeps an unclosed raw tag from hiding the next one.
     *
     * @param string $html
     * @param bool $skipLabels Leaves out the headings that a static render writes for the titles of tabs and the like.
     *
     * @return list<array{tag: string, id: string, start: int, end: int}>
     */
    private function openings(string $html, bool $skipLabels = false): array
    {
        $attribute = self::ATTRIBUTE;
        // A section takes the id of its heading, and a level above 6 is a `<div role="heading">`.
        $pattern = "~(?=(?:<section((?:{$attribute})*)>\\s*)?<(?:(h[1-6])((?:{$attribute})*)|(div)((?:{$attribute})*?\\srole=\"heading\"(?:{$attribute})*))>())~";
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $openings = [];
        $seen = [];
        foreach ($matches as $groups) {
            // A heading in a section matches with it and once more on its own.
            $start = max($groups[2][1], $groups[4][1]);
            if (isset($seen[$start])) {
                continue;
            }
            $seen[$start] = true;
            $match = array_column($groups, 0);
            if ($skipLabels && $match[2] === 'h3' && $this->isLabel($match[1], $match[3])) {
                continue;
            }
            $id = preg_match('~\sid="([^"]*)"~', $match[3] . $match[5] . $match[1], $found) === 1 ? $this->decoded($found[1]) : '';
            $openings[] = ['tag' => $match[2] . $match[4], 'id' => $id, 'start' => $start, 'end' => $groups[6][1]];
        }

        return $openings;
    }

    private function isLabel(string $section, string $heading): bool
    {
        preg_match('~\sclass="([^"]*)"~', $section, $class);
        foreach (explode(' ', $class[1] ?? '') as $name) {
            if ((self::LABELS[$name] ?? null) === $heading) {
                return true;
            }
        }

        return false;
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
