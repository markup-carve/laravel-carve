<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\View\Components;

use Illuminate\View\Component;
use InvalidArgumentException;
use MarkupCarve\LaravelCarve\RenderedCarve;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use Stringable;

/**
 * <x-carve :source="$post->body" profile="comment" id-prefix="post-" />
 *
 * <x-carve>
 *     # Hello {{ $name }}
 * </x-carve>
 *
 * Slot content is dedented, so it can follow the template's indentation.
 */
class Carve extends Component
{
    /**
     * A zero width space in front of the slot. Laravel trims the slot, which would drop the first line's indentation.
     *
     * @var string
     */
    private const SLOT_START = "\u{200B}";

    public function __construct(
        public RenderedCarve|string|null $source = null,
        public ?string $profile = null,
        public ?string $idPrefix = null,
    ) {
    }

    public function render(): string
    {
        // A view name, not a closure: a closure's string is compiled as
        // Blade, which would turn rendered user content into template code.
        return 'carve::components.carve';
    }

    /**
     * Compiled Blade calls this inside the output buffer of the slot, right before the slot content.
     *
     * @param array<string, mixed> $attributes
     *
     * @return $this
     */
    public function withAttributes(array $attributes)
    {
        echo self::SLOT_START;

        return parent::withAttributes($attributes);
    }

    public function toHtml(Stringable|string $slot): string
    {
        if ($this->source instanceof RenderedCarve && $this->profile === null) {
            if (($this->idPrefix ?? '') !== '') {
                throw new InvalidArgumentException('An id prefix needs the profile to render with when the Carve source is already rendered; add the profile attribute to <x-carve>.');
            }

            return $this->source->html;
        }

        $slot = (string)$slot;
        if (str_starts_with($slot, self::SLOT_START)) {
            $slot = substr($slot, strlen(self::SLOT_START));
        }

        // {{ }} in the slot has already HTML-escaped its value. Carve escapes
        // text itself, so decode first: otherwise "&lt;" renders as "&amp;lt;"
        // and "&#039;" parses as a #039 tag.
        $source = ($this->source instanceof RenderedCarve ? $this->source->source : $this->source) ?? html_entity_decode(self::dedent($slot), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return app(CarveManager::class)->toHtml($source, $this->profile, $this->idPrefix);
    }

    public static function dedent(string $text): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));

        // Drop blank lines around the content so the first line's indent is real.
        while ($lines !== [] && trim($lines[0]) === '') {
            array_shift($lines);
        }
        while ($lines !== [] && trim((string)end($lines)) === '') {
            array_pop($lines);
        }

        $indent = null;
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $indent = min($indent ?? PHP_INT_MAX, strlen($line) - strlen(ltrim($line, " \t")));
            }
        }

        return implode("\n", array_map(fn (string $line): string => substr($line, $indent ?? 0), $lines));
    }
}
