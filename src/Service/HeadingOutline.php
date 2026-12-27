<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use stdClass;

/**
 * The headings of a rendered document. All of them come from one render of the whole tree, so notes, section numbers and
 * references read as they do on the page; a heading the render does not write has no entry.
 *
 * @internal
 */
final readonly class HeadingOutline
{
    /**
     * @var int
     */
    private const JSON_DEPTH = 100000;

    /**
     * @param \MarkupCarve\Carve\Options $options Render options without includes, sections or strict losses.
     * @param list<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param int $shift
     */
    public function __construct(private Options $options, private array $transforms, private int $shift)
    {
    }

    /**
     * @return list<array{level: int, text: string, html: string, id: string}>
     */
    public function of(Document $tree): array
    {
        if (!(new NodeWalker($tree))->filter(Heading::class)->valid()) {
            return [];
        }
        $marker = 'data-carve-outline-' . bin2hex(random_bytes(8));
        $marked = $this->marked($tree, $marker);
        $html = $this->transforms === []
            ? Carve::render($marked, $this->options)
            : Carve::renderWithDocumentTransforms($marked, $this->transforms, $this->options)->html;
        // A level above 6 is a `<div role="heading">`.
        $attribute = '\s[^\s"=>]+(?:="[^"]*")?';
        $pattern = "~<(h[1-6]|div)(?:{$attribute})*?\\s{$marker}=\"(\\d+)\"(?:{$attribute})*>(.*?)</\\1>~s";
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER);
        $rendered = [];
        foreach ($matches as $match) {
            $rendered[(int)$match[2]] ??= $match[3];
        }

        $outline = [];
        foreach ((new NodeWalker($marked))->filter(Heading::class) as $heading) {
            if (!$heading instanceof Heading) {
                continue;
            }
            $inner = $rendered[$this->index($heading, $marker)] ?? null;
            if ($inner === null) {
                continue;
            }
            $outline[] = [
                // The page renders the shifted level (C2-H-208), so the TOC reports it.
                'level' => $heading->level + $this->shift,
                'text' => trim($this->text($heading, $this->linkLabels($inner))),
                'html' => $inner,
                'id' => $heading->attrs->id ?? $heading->generatedId ?? '',
            ];
        }

        return $outline;
    }

    /**
     * A copy of the tree whose headings each carry a number in the attribute `$marker`.
     */
    private function marked(Document $tree, string $marker): Document
    {
        $json = json_decode(Carve::encodeTree($tree), false, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        $count = 0;
        $this->mark($json, $marker, $count);
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

        return Carve::decodeTree(json_encode($json, $flags, self::JSON_DEPTH), new Options(extensions: $this->options->extensions));
    }

    private function mark(mixed $value, string $marker, int &$count): void
    {
        if ($value instanceof stdClass && ($value->type ?? null) === 'heading') {
            $value->attrs ??= new stdClass();
            $value->attrs->keyValues = [...($value->attrs->keyValues ?? []), [$marker, (string)$count++]];
        }
        if (!$value instanceof stdClass && !is_array($value)) {
            return;
        }
        foreach (is_array($value) ? $value : get_object_vars($value) as $key => $item) {
            // Host data may look like a node but is none.
            if ($key !== 'data') {
                $this->mark($item, $marker, $count);
            }
        }
    }

    private function index(Heading $heading, string $marker): int
    {
        foreach ($heading->attrs->keyValues ?? [] as [$key, $value]) {
            if ($key === $marker) {
                return (int)$value;
            }
        }

        return -1;
    }

    /**
     * The visible text of the links to a target on the same page, by target id.
     *
     * @return array<string, string>
     */
    private function linkLabels(string $html): array
    {
        preg_match_all('~<a href="#([^"]*)"[^>]*>(.*?)</a>~s', $html, $links, PREG_SET_ORDER);
        $labels = [];
        foreach ($links as [, $target, $label]) {
            $labels[rawurldecode($this->decoded($target))] ??= $this->decoded(strip_tags($label));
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
     * @param array<string, string> $labels
     */
    private function text(Node $node, array $labels): string
    {
        if ($node instanceof Xref) {
            return $labels[$node->key] ?? '';
        }
        if ($node instanceof SmartPunctuation && !$this->options->smartTypography) {
            return $node->source;
        }
        $children = $node instanceof InlineFootnote || $node instanceof Ruby || $node instanceof InlineExtension
            ? []
            : (new NodeWalker($node))->children($node);
        if ($children === []) {
            return Carve::plainText($node);
        }

        return implode('', array_map(fn (Node $child): string => $this->text($child, $labels), $children));
    }
}
