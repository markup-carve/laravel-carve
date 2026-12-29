<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use Closure;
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
        $this->collect($view, new NodeWalker($view), null, $headings, $uncertain);
        $targets = [];
        $total = [];
        foreach ($headings as $heading) {
            $id = $this->id($heading);
            $targets[$id] ??= $this->text($heading, []);
            $pageId = $this->pageId($heading);
            $total[$pageId] = ($total[$pageId] ?? 0) + 1;
        }
        unset($targets['']);
        $rendered = $this->rendered($html);
        $unnamed = $this->unnamed($headings, $uncertain, $html);
        $definitions = null;
        $next = [];
        $outline = [];
        foreach ($headings as $at => $heading) {
            $id = $this->pageId($heading);
            $found = $rendered[$id] ?? [];
            if ($id !== '' && $found === []) {
                continue;
            }
            if (isset($unnamed[$at])) {
                $inner = $unnamed[$at];
            } elseif ($id !== '' && count($found) === $total[$id]) {
                $position = $next[$id] = ($next[$id] ?? -1) + 1;
                $inner = $found[$position];
            } else {
                $definitions ??= $this->definitions($view);
                $page = Carve::render($view->withChildren([$heading, ...$definitions]), $this->single);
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
     * The headings below a node in page order. An extension holds its content twice, in its slots and in its fallback, and
     * the page shows the slots only when a renderer writes it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeWalker $walker
     * @param \MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\BlockExtension|null $inside The note, or the
     *   extension with a renderer of the host, that holds the node.
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\BlockExtension> $uncertain The
     *   holder of a heading by the position of the heading in the list.
     */
    private function collect(Node $node, NodeWalker $walker, Footnote|BlockExtension|null $inside, array &$headings, array &$uncertain): void
    {
        if ($node instanceof Heading) {
            if ($inside !== null) {
                $uncertain[count($headings)] = $inside;
            }
            $headings[] = $node;

            return;
        }
        if ($node instanceof Footnote) {
            $inside ??= $node;
        }
        $children = null;
        $host = null;
        $start = count($headings);
        if ($node instanceof BlockExtension) {
            $host = $this->renderers[$node->name . ' ' . $node->version] ?? null;
            if ($host === null) {
                $children = $node->fallback;
            } else {
                $inside = $host ? $node : $inside;
                $children = $walker->children($node->withFallback([]));
            }
        }
        foreach ($children ?? $walker->children($node) as $child) {
            if ($child instanceof Node) {
                $this->collect($child, $walker, $inside, $headings, $uncertain);
            }
        }
        if ($host !== null) {
            $this->collectFallback($node, $walker, $host, $start, $headings, $uncertain);
        }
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\BlockExtension> $uncertain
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
        foreach ($node->fallback as $child) {
            if ($child instanceof Node) {
                $this->collect($child, $walker, $node, $fallback, $ignored);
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
     * The inner HTML of the headings without an id, by their position in the list. They stand on the page in document order,
     * before the notes; without the same number of headings there, none is certain.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\BlockExtension> $uncertain
     * @param string $html
     *
     * @return array<int, string>
     */
    private function unnamed(array $headings, array $uncertain, string $html): array
    {
        $positions = [];
        foreach ($headings as $at => $heading) {
            if ($this->pageId($heading) !== '') {
                continue;
            }
            $inside = $uncertain[$at] ?? null;
            if ($inside instanceof BlockExtension) {
                // A renderer of the host can leave out headings and write its own.
                return [];
            }
            if ($inside === null) {
                $positions[] = $at;
            }
        }
        if ($positions === []) {
            return [];
        }
        $notes = strrpos($html, '<section role="doc-endnotes"');
        $found = $this->rendered($notes === false ? $html : substr($html, 0, $notes), $this->single->mode === RenderMode::Static)[''] ?? [];

        if (count($found) !== count($positions)) {
            return [];
        }
        $unnamed = array_combine($positions, $found);
        foreach ($this->single->rawHtml ? $positions : [] as $at) {
            foreach ((new NodeWalker($headings[$at]))->all() as $node) {
                if ($node instanceof RawInline) {
                    // Raw HTML can end the heading early on the page.
                    unset($unnamed[$at]);
                }
            }
        }

        return $unnamed;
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
     * @param string $html
     * @param bool $skipLabels Leaves out the headings that a static render writes for the titles of tabs and the like.
     *
     * @return array<string, list<string>>
     */
    private function rendered(string $html, bool $skipLabels = false): array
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
            if ($skipLabels && $match[2] === 'h3' && $this->isLabel($match[1], $match[3])) {
                continue;
            }
            $id = preg_match('~\sid="([^"]*)"~', $match[3] . $match[5] . $match[1], $found) === 1 ? $this->decoded($found[1]) : '';
            $rendered[$id][] = $match[6];
        }

        return $rendered;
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
