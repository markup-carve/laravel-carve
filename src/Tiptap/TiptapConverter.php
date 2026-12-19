<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tiptap;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\ProseMirror\IgnoredAttribute;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use MarkupCarve\LaravelCarve\Service\CarveManager;

/**
 * Tiptap (ProseMirror) JSON to Carve and back through the carve-php ProseMirror bridge, and the exports of such a
 * document. Each export converts the document to Carve source and hands it to the named converter profile.
 */
class TiptapConverter
{
    /**
     * @param \MarkupCarve\LaravelCarve\Service\CarveManager $manager
     * @param array<string, mixed> $mapping The application's own nodes and marks, as the bridge's `mapping` option.
     * @param string|null $converter The default converter profile for the exports.
     */
    public function __construct(
        private readonly CarveManager $manager,
        private readonly array $mapping = [],
        private readonly ?string $converter = null,
    ) {
    }

    /**
     * Canonical Carve source of the document.
     *
     * @param \MarkupCarve\LaravelCarve\Tiptap\CarveDocument|array<string, mixed>|string $document
     */
    public function toCarve(CarveDocument|array|string $document): string
    {
        return $this->bridge()->convert(CarveDocument::from($document)->toArray());
    }

    /**
     * The Tiptap document of Carve source, for the editor's `setContent()`.
     *
     * @return array<string, mixed>
     */
    public function fromCarve(string $source): array
    {
        return $this->renderer()->renderSource($source);
    }

    /**
     * The attributes the bridge does not keep, each with the JSON pointer of its node or mark.
     *
     * @param \MarkupCarve\LaravelCarve\Tiptap\CarveDocument|array<string, mixed>|string $document
     *
     * @return array<array{path: string, type: string, attribute: string, value: mixed}>
     */
    public function ignoredAttributes(CarveDocument|array|string $document): array
    {
        return $this->convert($document)[1];
    }

    /**
     * The Carve source and the ignored attributes of one conversion.
     *
     * @param \MarkupCarve\LaravelCarve\Tiptap\CarveDocument|array<string, mixed>|string $document
     *
     * @return array{0: string, 1: array<array{path: string, type: string, attribute: string, value: mixed}>}
     */
    public function convert(CarveDocument|array|string $document): array
    {
        $bridge = $this->bridge();
        $source = $bridge->convert(CarveDocument::from($document)->toArray());

        return [
            $source,
            array_map(
                static fn (IgnoredAttribute $entry): array => [
                    'path' => $entry->path,
                    'type' => $entry->nodeType,
                    'attribute' => $entry->attribute,
                    'value' => json_decode($entry->value->json, true, 512, JSON_THROW_ON_ERROR),
                ],
                $bridge->ignoredAttributes(),
            ),
        ];
    }

    /**
     * @param \MarkupCarve\LaravelCarve\Tiptap\CarveDocument|array<string, mixed>|string $document
     * @param string|null $converter
     */
    public function plainText(CarveDocument|array|string $document, ?string $converter = null): string
    {
        return $this->manager->toText($this->toCarve($document), $converter ?? $this->converter);
    }

    /**
     * @param \MarkupCarve\LaravelCarve\Tiptap\CarveDocument|array<string, mixed>|string $document
     * @param string|null $converter
     */
    public function markdown(CarveDocument|array|string $document, ?string $converter = null): string
    {
        return $this->manager->toMarkdown($this->toCarve($document), $converter ?? $this->converter);
    }

    /**
     * @param \MarkupCarve\LaravelCarve\Tiptap\CarveDocument|array<string, mixed>|string $document
     * @param string|null $converter
     */
    public function html(CarveDocument|array|string $document, ?string $converter = null): string
    {
        return $this->manager->toHtml($this->toCarve($document), $converter ?? $this->converter);
    }

    /**
     * Lint findings of the document's Carve source. `pointerFor()` gives the editor node of a finding's `path`.
     *
     * @param \MarkupCarve\LaravelCarve\Tiptap\CarveDocument|array<string, mixed>|string $document
     * @param array<string, \MarkupCarve\Carve\Option\RuleState|bool|string> $rules Rule states over `carve.lint.rules`.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function lint(CarveDocument|array|string $document, array $rules = []): array
    {
        return $this->manager->lint($this->toCarve($document), rules: $rules);
    }

    /**
     * The JSON pointer of the Tiptap node a tree path (such as a lint finding's `path`) came from.
     *
     * @param \MarkupCarve\LaravelCarve\Tiptap\CarveDocument|array<string, mixed>|string $document
     * @param string $treePath
     */
    public function pointerFor(CarveDocument|array|string $document, string $treePath): ?string
    {
        $bridge = $this->bridge();
        $bridge->toTree(CarveDocument::from($document)->toArray());

        return $bridge->pointerFor($treePath);
    }

    private function bridge(): ProseMirrorToCarve
    {
        return new ProseMirrorToCarve($this->typedMapping());
    }

    private function renderer(): ProseMirrorRenderer
    {
        return new ProseMirrorRenderer($this->typedMapping());
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @return array{nodes: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>, marks: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>}
     */
    private function typedMapping(): array
    {
        $mapping = ['nodes' => [], 'marks' => []];
        foreach ($this->mapping as $kind => $entries) {
            if (($kind !== 'nodes' && $kind !== 'marks') || !is_array($entries)) {
                throw new InvalidArgumentException('Tiptap mapping needs nodes and marks maps.');
            }
            foreach ($entries as $name => $entry) {
                if (!is_string($name)) {
                    throw new InvalidArgumentException('Tiptap mapping names must be strings.');
                }
                $mapping[$kind][$name] = $this->mappingEntry($entry);
            }
        }

        return $mapping;
    }

    private function mappingEntry(mixed $entry): MappingEntry
    {
        if ($entry instanceof MappingEntry) {
            return $entry;
        }
        if (!is_array($entry)) {
            throw new InvalidArgumentException('Tiptap mapping entries must be maps.');
        }
        $ignored = $entry['ignoredAttributes'] ?? [];
        if (!is_array($ignored) || !array_is_list($ignored)) {
            throw new InvalidArgumentException('Tiptap ignored attributes must be a list.');
        }
        foreach ($ignored as $attribute) {
            if (!is_string($attribute)) {
                throw new InvalidArgumentException('Tiptap ignored attributes must be strings.');
            }
        }
        $carve = ($entry['carve'] ?? false) === true;
        $marks = ($entry['marks'] ?? false) === true;
        $toTree = $entry['toTree'] ?? null;
        $fromTree = $entry['fromTree'] ?? null;
        if ($toTree instanceof Closure || $fromTree instanceof Closure) {
            if (($toTree !== null && !$toTree instanceof Closure) || ($fromTree !== null && !$fromTree instanceof Closure)) {
                throw new InvalidArgumentException('Tiptap mapping callbacks must be closures.');
            }

            return MappingEntry::custom($toTree, $fromTree, $carve, $marks, $ignored);
        }
        if (!is_string($entry['as'] ?? null)) {
            throw new InvalidArgumentException('Tiptap mapping entries need a placement or callbacks.');
        }
        $placement = Placement::tryFrom($entry['as']);
        $class = $entry['class'] ?? '';
        $attributes = $entry['attributes'] ?? [];
        if ($placement === null || !is_string($class) || !is_array($attributes)) {
            throw new InvalidArgumentException('Invalid Tiptap mapping entry.');
        }
        foreach ($attributes as $attribute) {
            if (!is_string($attribute)) {
                throw new InvalidArgumentException('Tiptap mapping attributes must be strings.');
            }
        }

        return MappingEntry::declared($placement, $class, array_values($attributes), ($entry['content'] ?? false) === true, $carve, $marks, $ignored);
    }
}
