<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ViewTransform;

/**
 * The headings of one page render. Register `extension()` first, so it sees the resolved view before other transforms add
 * numbers or links to a heading. The inner HTML is read from the page, so notes, section numbers and references are the
 * same in both; a heading the render did not write has no entry.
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

    public function __construct(private readonly bool $smartTypography)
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
        $headings = $this->headings();
        if ($headings === []) {
            return [];
        }
        $rendered = $this->rendered($html);
        // Only the order names a heading without an id, and raw HTML or a note may add headings to the page.
        $ordered = count($rendered[''] ?? []) === count(array_filter($headings, fn (Heading $node): bool => $this->id($node) === ''));
        $next = [];
        $outline = [];
        foreach ($headings as $heading) {
            $id = $this->id($heading);
            $position = $next[$id] = ($next[$id] ?? -1) + 1;
            $inner = $rendered[$id][$position] ?? null;
            if ($inner === null && ($id !== '' || !isset($rendered['']))) {
                continue;
            }
            $exact = $inner !== null && ($id !== '' || $ordered);
            $labels = $exact ? $this->linkLabels($inner) : [];
            $text = trim($this->text($heading, $labels));
            $outline[] = [
                'level' => $heading->level,
                'text' => $text,
                'html' => $exact ? $inner : htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'id' => $id,
            ];
        }

        return $outline;
    }

    /**
     * The headings of the view in order. A note is written at the end of the page or not at all, so a heading in one is
     * listed only when its id can name it.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private function headings(): array
    {
        if ($this->view === null) {
            return [];
        }
        $inNote = [];
        foreach ((new NodeWalker($this->view))->filter(Footnote::class) as $note) {
            foreach ((new NodeWalker($note))->filter(Heading::class) as $node) {
                $inNote[spl_object_id($node)] = true;
            }
        }
        $headings = [];
        foreach ((new NodeWalker($this->view))->filter(Heading::class) as $node) {
            if ($node instanceof Heading && ($this->id($node) !== '' || !isset($inNote[spl_object_id($node)]))) {
                $headings[] = $node;
            }
        }

        return $headings;
    }

    private function id(Heading $heading): string
    {
        return $heading->attrs->id ?? $heading->generatedId ?? '';
    }

    /**
     * The inner HTML of the page's headings by id, each list in page order.
     *
     * @return array<string, list<string>>
     */
    private function rendered(string $html): array
    {
        $attribute = self::ATTRIBUTE;
        // A section takes the id of its heading, and a level above 6 is a `<div role="heading">`.
        $pattern = "~(?:<section((?:{$attribute})*)>\\s*)?<(?:(h[1-6])((?:{$attribute})*)|(div)((?:{$attribute})*?\\srole=\"heading\"(?:{$attribute})*))>(.*?)</(?:\\2|\\4)>~s";
        // Trusted raw HTML may hold heading tags that are not elements of the page.
        $html = preg_replace('~<!--.*?-->|<(script|style|template|textarea)\b.*?</\1>~si', '', $html) ?? $html;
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
        preg_match_all('~<a((?:' . self::ATTRIBUTE . ')*)>(.*?)</a>~s', $html, $links, PREG_SET_ORDER);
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
        if ($node instanceof SmartPunctuation && !$this->smartTypography) {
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
