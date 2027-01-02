<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options;
use MarkupCarve\LaravelCarve\RenderedCarve;

class CarveManager
{
    private ?CarveConverter $rawConverter = null;

    /**
     * @var array<string, \MarkupCarve\LaravelCarve\Service\CarveConverterInterface>
     */
    private array $resolved = [];

    /**
     * @var array<string, list<\Closure(\MarkupCarve\LaravelCarve\Service\CarveConverter): void>>
     */
    private array $customizers = [];

    /**
     * @var array<string, int>
     */
    private array $appliedCustomizers = [];

    /**
     * @param array<string, \MarkupCarve\LaravelCarve\Service\CarveConverterInterface|\Closure(): \MarkupCarve\LaravelCarve\Service\CarveConverterInterface> $converters
     * @param string $defaultConverter
     * @param \MarkupCarve\LaravelCarve\Service\LintRules $lintRules Rule states from `carve.lint.rules`.
     */
    public function __construct(
        private array $converters,
        private string $defaultConverter = 'default',
        private LintRules $lintRules = new LintRules(),
    ) {
    }

    /**
     * Convert Carve markup to HTML using the named converter (or default).
     *
     * `$idPrefix` goes in front of every id and in-page link of the HTML; give each text of a page its own.
     */
    public function toHtml(string $carve, ?string $converter = null, ?string $idPrefix = null): string
    {
        return $this->getHtmlConverter($converter, $idPrefix)->toHtml($carve);
    }

    public function toHtmlFile(string $path, ?string $converter = null, ?string $idPrefix = null): string
    {
        return $this->getHtmlConverter($converter, $idPrefix)->toHtmlFile($path);
    }

    /**
     * @return array{value: string, warnings: list<array<string, mixed>>, dependencies: list<array{path: string, resolved: bool}>, suppressedWarnings: int}
     */
    public function toHtmlFileWithReport(string $path, ?string $converter = null, ?string $idPrefix = null): array
    {
        return $this->getHtmlConverter($converter, $idPrefix)->toHtmlFileWithReport($path);
    }

    /**
     * Convert Carve markup to HTML without safe mode (trusted content only).
     */
    public function toHtmlRaw(string $carve, ?string $idPrefix = null): string
    {
        return $this->getRawConverter()->withIdPrefix($idPrefix ?? '')->toHtml($carve);
    }

    /**
     * Convert Carve markup to plain text using the named converter (or default).
     */
    public function toText(string $carve, ?string $converter = null): string
    {
        return $this->getConverter($converter)->toText($carve);
    }

    /**
     * Render Carve markup as Markdown using the named converter (or default).
     */
    public function toMarkdown(string $carve, ?string $converter = null): string
    {
        return $this->getConverter($converter)->toMarkdown($carve);
    }

    /**
     * Render Carve markup as ANSI terminal output using the named converter
     * (or default).
     */
    public function toAnsi(string $carve, ?string $converter = null): string
    {
        return $this->getConverter($converter)->toAnsi($carve);
    }

    /**
     * Get a named converter instance.
     */
    public function converter(?string $name = null): CarveConverterInterface
    {
        return $this->getConverter($name);
    }

    /**
     * @return array<string, \MarkupCarve\LaravelCarve\Service\CarveConverterInterface>
     */
    public function getConverters(): array
    {
        $result = [];
        foreach (array_keys($this->converters) as $name) {
            $result[$name] = $this->getConverter($name);
        }

        return $result;
    }

    public function profile(?string $name = null): CarveConverterInterface
    {
        return $this->getConverter($name);
    }

    public function getDefaultProfile(): string
    {
        return $this->defaultConverter;
    }

    /**
     * @return list<string>
     */
    public function profiles(): array
    {
        return array_keys($this->converters);
    }

    /**
     * @param string $name
     * @param \Closure(\MarkupCarve\LaravelCarve\Service\CarveConverter): void $callback
     *
     * @throws \InvalidArgumentException
     */
    public function extend(string $name, Closure $callback): static
    {
        if (!isset($this->converters[$name])) {
            throw new InvalidArgumentException(sprintf('Carve converter "%s" not found.', $name));
        }
        $this->customizers[$name][] = $callback;
        unset($this->resolved[$name]);

        return $this;
    }

    public function flush(): void
    {
        $this->resolved = [];
    }

    public function render(string $source, ?string $converter = null, ?string $idPrefix = null): RenderedCarve
    {
        $instance = $this->getHtmlConverter($converter, $idPrefix);

        return $instance instanceof CarveConverter
            ? $instance->render($source)
            : new RenderedCarve($source, $instance->toHtml($source));
    }

    public function renderFile(string $path, ?string $converter = null, ?string $idPrefix = null): RenderedCarve
    {
        $instance = $this->getHtmlConverter($converter, $idPrefix);
        if ($instance instanceof CarveConverter) {
            return $instance->renderFile($path);
        }
        $source = file_get_contents($path);
        if ($source === false) {
            throw new InvalidArgumentException('Carve source is not readable.');
        }
        $report = $instance->toHtmlFileWithReport($path);

        return new RenderedCarve($source, $report['value'], warnings: $report['warnings'], dependencies: $report['dependencies'], suppressedWarnings: $report['suppressedWarnings']);
    }

    public function parse(string $source, ?string $converter = null): Document
    {
        return $this->getConverter($converter)->parse($source);
    }

    /**
     * @param string $source
     * @param string $flavor `gfm` (the default, as the 0.1 importer read) or `markdown` for strict CommonMark, which
     *   keeps GFM tables, task lists and alerts as text.
     *
     * @throws \InvalidArgumentException
     */
    public function fromMarkdown(string $source, string $flavor = 'gfm'): string
    {
        if (!in_array($flavor, ['markdown', 'gfm'], true)) {
            throw new InvalidArgumentException(sprintf('Markdown flavor must be "markdown" or "gfm", not "%s".', $flavor));
        }

        return $this->importResult($source, ImportFormat::from($flavor))->source;
    }

    public function fromHtml(string $source): string
    {
        return $this->importResult($source, ImportFormat::Html)->source;
    }

    /**
     * The converted `source` with the `diagnostics` of the import, which name what Carve could not keep.
     */
    public function importResult(string $source, ImportFormat $format): ImportResult
    {
        return Carve::importDocument($source, host: new PhpImport($format));
    }

    /**
     * Canonical Carve source, as `carve fmt` prints it.
     */
    public function format(string $source, bool $alignTables = false): string
    {
        return Carve::format($source, new Options(alignTables: $alignTables));
    }

    /**
     * With an include root, included files are linted too and their findings
     * carry `file` and `includedBy`. `$rules` turns rules on or off over the configured `carve.lint.rules`.
     *
     * @param string $source
     * @param string|null $includeRoot
     * @param string|null $sourcePath
     * @param array<string, \MarkupCarve\Carve\Option\RuleState|bool|string> $rules
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function lint(string $source, ?string $includeRoot = null, ?string $sourcePath = null, array $rules = []): array
    {
        $root = $includeRoot === null ? false : realpath($includeRoot);
        $path = $sourcePath === null ? false : realpath(str_starts_with($sourcePath, '/') ? $sourcePath : $root . '/' . $sourcePath);
        if ($root !== false && $path !== false && str_starts_with($path, rtrim($root, '/') . '/')) {
            // The file resolver names files from the root; an absolute entry name would hide a self-include.
            $sourcePath = substr($path, strlen(rtrim($root, '/')) + 1);
        }
        $options = $this->lintRules->with(LintRules::from($rules))->options(
            $includeRoot === null ? null : new Includes(FileResolver::forRoot($includeRoot), $sourcePath),
        );

        return array_values(Carve::lint($source, $options));
    }

    private function getConverter(?string $name): CarveConverterInterface
    {
        $name ??= $this->defaultConverter;
        if (!isset($this->converters[$name])) {
            throw new InvalidArgumentException(sprintf(
                'Carve converter "%s" not found. Available converters: %s',
                $name,
                implode(', ', array_keys($this->converters)),
            ));
        }

        if (!isset($this->resolved[$name])) {
            $definition = $this->converters[$name];
            $converter = $definition instanceof Closure ? $definition() : $definition;
            $callbacks = $this->customizers[$name] ?? [];
            $applied = $definition instanceof Closure ? 0 : ($this->appliedCustomizers[$name] ?? 0);
            foreach (array_slice($callbacks, $applied) as $customizer) {
                if ($converter instanceof CarveConverter) {
                    $customizer($converter);
                }
            }
            if (!$definition instanceof Closure) {
                $this->appliedCustomizers[$name] = count($callbacks);
            }
            $this->resolved[$name] = $converter;
        }

        return $this->resolved[$name];
    }

    private function getHtmlConverter(?string $name, ?string $idPrefix): CarveConverterInterface
    {
        $converter = $this->getConverter($name);
        if ($idPrefix === null) {
            return $converter;
        }
        if ($converter instanceof CarveConverter) {
            return $converter->withIdPrefix($idPrefix);
        }
        if ($idPrefix === '') {
            return $converter;
        }

        throw new InvalidArgumentException(sprintf(
            'Carve converter "%s" does not support an id prefix; it must extend %s.',
            $name ?? $this->defaultConverter,
            CarveConverter::class,
        ));
    }

    private function getRawConverter(): CarveConverter
    {
        $options = ['rawHtml' => true];
        $default = isset($this->converters[$this->defaultConverter]) ? $this->getConverter(null) : null;
        if ($default instanceof CarveConverter && isset($default->options()['urlPolicy'])) {
            $options['urlPolicy'] = $default->options()['urlPolicy'];
        }
        if ($this->rawConverter?->options() !== $options) {
            $this->rawConverter = new CarveConverter(options: $options);
        }

        return $this->rawConverter;
    }
}
