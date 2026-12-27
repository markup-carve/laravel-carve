<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;

/**
 * The headings of a rendered page. Their HTML is read from the page, so notes, section numbers and references are the
 * same in both; a heading the render did not write has no entry.
 *
 * @internal
 */
final readonly class HeadingOutline
{
    /**
     * @var string
     */
    private const ATTRIBUTE = '\s[^\s"=>]+(?:="[^"]*")?';

    public function __construct(private int $shift, private bool $smartTypography)
    {
    }

    /**
     * @return list<array{level: int, text: string, html: string, id: string}>
     */
    public function of(Document $tree, string $html): array
    {
        $headings = [];
        $withoutId = 0;
        foreach ((new NodeWalker($tree))->filter(Heading::class) as $node) {
            if ($node instanceof Heading) {
                $id = $node->attrs->id ?? $node->generatedId ?? '';
                $withoutId += $id === '' ? 1 : 0;
                $headings[] = [$node, $id];
            }
        }
        if ($headings === []) {
            return [];
        }

        $rendered = $this->rendered($html);
        // Only the order names a heading without an id, and raw HTML may add headings of its own.
        $ordered = count($rendered[''] ?? []) === $withoutId;
        $outline = [];
        foreach ($headings as [$heading, $id]) {
            $queue = $rendered[$id] ?? [];
            $inner = array_shift($queue);
            if ($inner === null) {
                continue;
            }
            $rendered[$id] = $queue;
            $labels = $this->linkLabels($inner);
            $text = trim($this->text($heading, $labels));
            $outline[] = [
                // The page renders the shifted level (C2-H-208), so the TOC reports it.
                'level' => $heading->level + $this->shift,
                'text' => $text,
                'html' => $id !== '' || $ordered ? $inner : htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'id' => $id,
            ];
        }

        return $outline;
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
        $pattern = "~(?:<section((?:{$attribute})*)>\\s*)?<(?:(h[1-6])((?:{$attribute})*)|(div)(\\srole=\"heading\"(?:{$attribute})*))>(.*?)</(?:\\2|\\4)>~s";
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
        $label = $labels[$target][0] ?? '';
        if ($label !== '') {
            $labels[$target] = array_slice($labels[$target], 1);
        }

        return $label;
    }
}
