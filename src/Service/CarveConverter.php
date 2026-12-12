<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use Composer\InstalledVersions;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use InvalidArgumentException;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Include\IncludeDependency;
use MarkupCarve\Carve\Output\OutputWriter;
use MarkupCarve\Carve\Output\WriterRegistry;
use MarkupCarve\LaravelCarve\RenderedCarve;
use Psr\Log\LoggerInterface;
use Throwable;

class CarveConverter implements CarveConverterInterface
{
    /**
     * @var string
     */
    public const OUTSIDE_ROOT = '[outside-root]';

    /**
     * @var array<string, mixed>
     */
    private array $options;

    private ?string $includeRoot = null;

    private WriterRegistry $writers;

    private string $cacheSignature;

    /**
     * @param array<string, mixed> $options
     * @param string|null $cacheVersion
     * @param string $cachePrefix
     * @param int|null $cacheTtl
     * @param \Psr\Log\LoggerInterface|null $logger
     * @param string|null $includeRoot
     * @param \Illuminate\Contracts\Cache\Repository|null $cache
     * @param list<\MarkupCarve\Carve\Output\OutputWriter> $writers
     */
    public function __construct(
        array $options = [],
        private ?CacheRepository $cache = null,
        ?string $includeRoot = null,
        private ?LoggerInterface $logger = null,
        private ?int $cacheTtl = null,
        private string $cachePrefix = 'laravel_carve',
        ?string $cacheVersion = null,
        array $writers = [],
    ) {
        if ($includeRoot !== null) {
            if (!str_starts_with($includeRoot, '/')) {
                throw new InvalidArgumentException('carve.include_root must be an existing absolute directory.');
            }
            $root = realpath($includeRoot);
            if ($root === false || !is_dir($root) || !str_starts_with($root, '/')) {
                throw new InvalidArgumentException('carve.include_root must be an existing absolute directory.');
            }
            $this->includeRoot = rtrim($root, DIRECTORY_SEPARATOR) ?: '/';
        }
        $this->options = $options;
        if (isset($options['includes'])) {
            // A custom store may change while the Carve source remains identical.
            $this->cache = null;
        }
        $this->writers = Carve::writers();
        foreach ($writers as $writer) {
            $this->registerWriter($writer);
        }
        try {
            $signatureOptions = $options;
            unset($signatureOptions['includes']);
            $state = serialize([$signatureOptions, $this->includeRoot]);
        } catch (Throwable) {
            $state = '';
            $this->cache = null;
        }
        $engineRef = InstalledVersions::getReference('markup-carve/carve-php') ?? 'unknown';
        $this->cacheSignature = hash('xxh3', Carve::class . $engineRef . $state . $cacheVersion);
    }

    /**
     * Carve::render keeps only a bundle's definitions; its document transforms run when passed explicitly.
     *
     * @param array<string, mixed> $options
     *
     * @return list<\MarkupCarve\Carve\Extension\DocumentTransform>
     */
    private static function transforms(array $options): array
    {
        $transforms = [];
        foreach (is_array($options['extensions'] ?? null) ? $options['extensions'] : [] as $extension) {
            if ($extension instanceof Bundle) {
                array_push($transforms, ...array_values($extension->transforms()));
            }
        }

        return $transforms;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function withTocRenderers(array $options): array
    {
        $defaults = [];
        foreach (is_array($options['extensions'] ?? null) ? $options['extensions'] : [] as $extension) {
            if ($extension instanceof ExtensionDefinition) {
                $definitions = [$extension];
            } elseif ($extension instanceof ExtensionProvider) {
                $definitions = $extension->definitions();
            } else {
                continue;
            }
            foreach ($definitions as $definition) {
                if (($definition->name === 'carve.toc' || $definition->name === 'carve.tocPlacement') && $definition->renderer === null) {
                    $defaults[$definition->name] = 'standard';
                }
            }
        }
        if ($defaults !== [] && is_array($options['renderers'] ?? null)) {
            $options['renderers'] = array_replace($defaults, $options['renderers']);
        } elseif ($defaults !== [] && ($options['renderers'] ?? null) === null) {
            $options['renderers'] = $defaults;
        }

        return $options;
    }

    /**
     * Convert the host's named profile settings at the engine boundary.
     *
     * @param array<string, scalar|object|array<array-key, scalar|object|array<array-key, scalar|object|null>|null>|null> $options
     */
    private function typedOptions(array $options): Options
    {
        $profile = $options['profile'] ?? 'full';
        $mode = $options['mode'] ?? 'interactive';
        $headingIds = $options['headingIds'] ?? 'keep-case';
        $softBreak = $options['softBreak'] ?? 'newline';
        if (!is_string($profile) || !is_string($mode) || !is_string($headingIds) || !is_string($softBreak)) {
            throw new InvalidArgumentException('Carve profile values must be strings.');
        }
        $rawHtml = $options['rawHtml'] ?? false;
        $smartTypography = $options['smartTypography'] ?? true;
        $sourceLines = $options['sourceLines'] ?? false;
        $sections = $options['sections'] ?? true;
        $strictLosses = $options['strictLosses'] ?? false;
        $roundtrip = $options['roundtrip'] ?? false;
        if (!is_bool($rawHtml) || !is_bool($smartTypography) || !is_bool($sourceLines)
            || !is_bool($sections) || !is_bool($strictLosses) || !is_bool($roundtrip)) {
            throw new InvalidArgumentException('Carve rendering flags must be booleans.');
        }
        $headingShift = $options['headingShift'] ?? OptionDefault::Unset;
        if (!is_int($headingShift) && $headingShift !== OptionDefault::Unset) {
            throw new InvalidArgumentException('Carve headingShift must be an integer.');
        }
        $symbols = $options['symbols'] ?? [];
        if (!is_array($symbols)) {
            throw new InvalidArgumentException('Carve symbols must be a map.');
        }
        $validSymbols = [];
        foreach ($symbols as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                throw new InvalidArgumentException('Carve symbols must map strings to strings.');
            }
            $validSymbols[$key] = $value;
        }
        $extensions = $options['extensions'] ?? [];
        if (!is_array($extensions) || !array_is_list($extensions)) {
            throw new InvalidArgumentException('Carve extensions must be a list.');
        }
        $validExtensions = [];
        foreach ($extensions as $extension) {
            if (!$extension instanceof ExtensionDefinition && !$extension instanceof ExtensionProvider) {
                throw new InvalidArgumentException('Carve extensions must be definitions or providers.');
            }
            $validExtensions[] = $extension;
        }
        $includes = $options['includes'] ?? null;
        $renderers = $options['renderers'] ?? [];
        $urlPolicy = $options['urlPolicy'] ?? [];
        $labels = $options['labels'] ?? [];
        $social = $options['social'] ?? null;
        if (($includes !== null && !is_array($includes)) || !is_array($renderers)
            || !is_array($urlPolicy) || !is_array($labels) || ($social !== null && !is_array($social))) {
            throw new InvalidArgumentException('Carve option maps must be arrays.');
        }

        return new Options(
            profile: RenderProfile::from($profile),
            mode: RenderMode::from($mode),
            rawHtml: $rawHtml,
            smartTypography: $smartTypography,
            sourceLines: $sourceLines,
            sections: $sections,
            strictLosses: $strictLosses,
            roundtrip: $roundtrip,
            headingIds: HeadingIds::from($headingIds),
            headingShift: $headingShift,
            softBreak: SoftBreak::from($softBreak),
            symbols: $validSymbols,
            extensions: $validExtensions,
            includes: $this->typedIncludes($includes),
            renderers: $this->typedRenderers($renderers),
            urlPolicy: $this->typedUrlPolicy($urlPolicy),
            labels: $this->typedLabels($labels),
            social: $this->typedSocial($social),
        );
    }

    private function typedIncludes(?array $config): ?Includes
    {
        return $config === null ? null : new Includes(...$config);
    }

    private function typedRenderers(array $config): Renderers
    {
        $renderers = [];
        foreach ($config as $name => $renderer) {
            $renderers[$name] = $renderer === 'standard' ? new StandardRenderer() : $renderer;
        }
        return new Renderers($renderers);
    }

    private function typedUrlPolicy(array $config): UrlPolicy
    {
        return new UrlPolicy(...$config);
    }

    private function typedLabels(array $config): Labels
    {
        return new Labels(...$config);
    }

    private function typedSocial(?array $config): ?Social
    {
        if ($config === null || $config === []) {
            return null;
        }
        if (array_key_exists('context', $config) && !$config['context'] instanceof JsonValue) {
            $config['context'] = new JsonValue(json_encode($config['context'], JSON_THROW_ON_ERROR));
        }
        return new Social(...$config);
    }

    public function registerWriter(OutputWriter $writer): void
    {
        $this->writers->register($writer);
        $this->cache = null;
    }

    public function setOption(string $name, mixed $value): void
    {
        $this->options[$name] = $value;
        $this->cache = null;
    }

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->options;
    }

    public function toHtml(string $carve): string
    {
        return $this->render($carve)->html;
    }

    public function render(string $carve): RenderedCarve
    {
        $key = $this->cachePrefix . '_render_' . $this->cacheSignature . '_' . hash('xxh3', $carve);
        $cached = $this->cache?->get($key);
        if ($cached instanceof RenderedCarve) {
            return $cached;
        }
        $result = Carve::renderWithDocumentTransforms($carve, self::transforms($this->options), $this->typedOptions(self::withTocRenderers($this->options)));
        [$toc, $frontmatter] = $this->metadata(Carve::parse($carve, $this->parseOptions()));
        $rendered = new RenderedCarve(
            $carve,
            $result->html,
            $toc,
            $frontmatter,
            warnings: $this->warnings($result->diagnostics, $carve),
        );
        $this->cache?->put($key, $rendered, $this->cacheTtl);

        return $rendered;
    }

    public function toHtmlFile(string $path): string
    {
        return $this->renderFile($path)->html;
    }

    public function toHtmlFileWithReport(string $path): array
    {
        $rendered = $this->renderFile($path);

        return [

            'value' => $rendered->html,
            'warnings' => $rendered->warnings,
            'dependencies' => $rendered->dependencies,
            'suppressedWarnings' => $rendered->suppressedWarnings,
        ];
    }

    public function renderFile(string $path): RenderedCarve
    {
        [$realPath, $source] = $this->readFile($path);
        $options = $this->fileOptions($realPath);
        $key = $this->cachePrefix . '_file_' . $this->cacheSignature . '_' . hash('xxh3', $realPath . $source);
        $cached = $this->cache?->get($key);
        if (
            is_array($cached) && isset($cached['states'], $cached['rendered'])
            && $cached['states'] === $this->dependencyStates(array_map(strval(...), array_keys($cached['states'])))
        ) {
            return $cached['rendered'];
        }

        $result = Carve::renderWithDocumentTransforms($source, self::transforms($options), $this->typedOptions(self::withTocRenderers($options)));
        $parseOptions = $this->parseOptions($options);
        $tree = Carve::parse($source, $parseOptions);
        $entries = $this->includeRoot === null || isset($this->options['includes'])
            ? [] : Carve::includeDependencies($tree, $parseOptions);
        $dependencies = [];
        $targets = [];
        foreach ($entries as $entry) {
            $identity = $entry->file ?? $entry->path;
            $dependencies[] = ['path' => $this->containedIdentity($identity), 'resolved' => $entry->read];
            $targets[] = $this->dependencyPath($entry, $realPath);
        }
        $warnings = $this->warnings($result->diagnostics, $source, $realPath);
        foreach ($warnings as $warning) {
            $this->logger?->warning('Carve diagnostic: {message}', $warning);
        }
        [$toc, $frontmatter] = $this->metadata($tree);
        $rendered = new RenderedCarve(
            $source,
            $result->html,
            $toc,
            $frontmatter,
            warnings: $warnings,
            dependencies: $dependencies,
        );
        $this->cache?->put($key, ['rendered' => $rendered, 'states' => $this->dependencyStates($targets)], $this->cacheTtl);

        return $rendered;
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @return array{string, string}
     */
    private function readFile(string $path): array
    {
        $realPath = realpath($path);
        if ($realPath === false || !is_file($realPath)) {
            throw new InvalidArgumentException(sprintf('Carve source is not a readable file: %s', $path));
        }
        $source = file_get_contents($realPath);
        if ($source === false) {
            throw new InvalidArgumentException(sprintf('Carve source is not a readable file: %s', $path));
        }
        if ($this->includeRoot !== null && !$this->insideRoot($realPath)) {
            throw new InvalidArgumentException('Carve source must be inside carve.include_root.');
        }

        return [$realPath, $source];
    }

    /**
     * @return array<string, mixed>
     */
    private function fileOptions(string $path): array
    {
        $options = $this->options;
        if (isset($options['includes']) && is_array($options['includes'])) {
            $options['includes']['file'] = $path;
        } elseif ($this->includeRoot !== null) {
            $options['includes'] = ['resolver' => FileResolver::forRoot($this->includeRoot), 'file' => $path];
        }

        return $options;
    }

    /**
     * Only options consumed by parse and resolve may enter parse calls.
     *
     * @param array<string, mixed>|null $options
     *
     * @return \MarkupCarve\Carve\Options
     */
    private function parseOptions(?array $options = null): Options
    {
        $options ??= $this->options;
        $headingIds = $options['headingIds'] ?? 'keep-case';
        if (!is_string($headingIds)) {
            throw new InvalidArgumentException('Carve headingIds must be a string.');
        }
        return new Options(
            includes: $this->typedIncludes($options['includes'] ?? null),
            extensions: $options['extensions'] ?? [],
            headingIds: HeadingIds::from($headingIds),
        );
    }

    /**
     * @return array{list<array{level: int, text: string, html: string, id: string}>, array{format: string, content: string}|null}
     */
    private function metadata(Document $tree): array
    {
        $toc = [];
        $frontmatter = null;
        $shift = $this->options['headingShift'] ?? 0;
        $shift = is_int($shift) ? $shift : 0;
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof Heading) {
                $text = $this->nodeText($node);
                $level = $node->level;
                $id = $node->generatedId ?? '';
                $toc[] = [

                    // The page renders the shifted level (C2-H-208), so the TOC reports it.
                    'level' => $level + $shift,
                    'text' => $text,
                    'html' => $this->headingHtml($tree, $node, $text),
                    'id' => $id,
                ];
            } elseif ($node instanceof Frontmatter) {
                $frontmatter = [
                    'format' => $node->format,
                    'content' => $node->value,
                ];
            }
        }

        return [$toc, $frontmatter];
    }

    private function nodeText(TypedNode $node): string
    {
        $text = '';
        foreach ((new NodeWalker($node))->walk() as $child) {
            if ($child instanceof Text) {
                $text .= $child->value;
            }
        }

        return $text;
    }

    private function headingHtml(Document $tree, Heading $heading, string $fallback): string
    {
        // Render the heading with the engine so every inline form follows the
        // active profile and URL policy. A one-heading root avoids rescanning
        // the rest of the document for each TOC entry.
        $single = new Document([$heading], $tree->astVersion);
        $options = $this->options;
        $options['sections'] = false;
        // A shifted level above 6 renders as a div, which the match below would miss.
        unset($options['headingShift']);
        $html = Carve::render($single, $this->typedOptions($options));
        if (preg_match('~<h[1-6](?:\\s[^>]*)?>(.*?)</h[1-6]>~s', $html, $match) === 1) {
            return $match[1];
        }

        return htmlspecialchars($fallback, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param \MarkupCarve\Carve\Include\IncludeDependency $entry
     * @param string $file
     */
    private function dependencyPath(IncludeDependency $entry, string $file): string
    {
        if ($this->includeRoot === null) {
            return '';
        }
        if ($entry->file !== null) {
            return rtrim($this->includeRoot, '/') . '/' . $entry->file;
        }
        if (str_starts_with($entry->path, '/')) {
            return $entry->path;
        }
        $from = $entry->from ?? $file;
        $base = str_starts_with($from, '/') ? dirname($from) : rtrim($this->includeRoot, '/') . '/' . dirname($from);

        return $base . '/' . $entry->path;
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, string|null>
     */
    private function dependencyStates(array $paths): array
    {
        $states = [];
        foreach ($paths as $path) {
            $real = realpath($path);
            $inside = $real !== false && $this->insideRoot($real);
            $states[$path] = $inside && is_file($real) ? (hash_file('xxh3', $real) ?: null) : null;
        }

        return $states;
    }

    private function containedIdentity(string $identity): string
    {
        if ($this->includeRoot === null) {
            return $identity;
        }
        if ($this->includeRoot === '/' && str_starts_with($identity, '/')) {
            return ltrim($identity, '/');
        }
        if (str_starts_with($identity, $this->includeRoot . '/')) {
            return substr($identity, strlen($this->includeRoot) + 1);
        }
        if (str_starts_with($identity, '/') || in_array('..', explode('/', $identity), true)) {
            return self::OUTSIDE_ROOT;
        }

        return $identity;
    }

    private function insideRoot(string $path): bool
    {
        return $this->includeRoot !== null && ($this->includeRoot === '/'
            ? str_starts_with($path, '/')
            : $path === $this->includeRoot || str_starts_with($path, $this->includeRoot . '/'));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param string $source
     * @param string|null $sourcePath
     *
     * @return list<array<string, mixed>>
     */
    private function warnings(array $diagnostics, string $source, ?string $sourcePath = null): array
    {
        $warnings = [];
        foreach ($diagnostics as $diagnostic) {
            $warningSource = $source;
            $identity = $diagnostic->file === null
                ? ($sourcePath === null ? null : $this->containedIdentity($sourcePath))
                : $this->containedIdentity($diagnostic->file);
            if ($this->includeRoot !== null && $identity !== null && $identity !== self::OUTSIDE_ROOT) {
                $candidate = realpath(rtrim($this->includeRoot, '/') . '/' . $identity);
                if (
                    $candidate !== false && is_file($candidate)
                    && $this->insideRoot($candidate)
                ) {
                    $included = file_get_contents($candidate);
                    if ($included !== false) {
                        $warningSource = $included;
                    }
                }
            }
            $offset = max(0, $diagnostic->range?->startOffset ?? 0);
            $prefix = substr($warningSource, 0, $offset);
            $line = substr_count($prefix, "\n") + 1;
            $previous = strrpos($prefix, "\n");
            $column = $offset - ($previous === false ? -1 : $previous);
            $warnings[] = [

                'rule' => $diagnostic->code->value,
                'message' => $diagnostic->message,
                'file' => $identity,
                'line' => $line,
                'column' => $column,
            ];
        }

        return $warnings;
    }

    public function renderFileAs(string $path, string $format): string
    {
        if ($format === 'html') {
            return $this->renderFile($path)->html;
        }
        [$realPath, $source] = $this->readFile($path);

        return $this->writeTarget($format, $source, $this->fileOptions($realPath));
    }

    public function toText(string $carve): string
    {
        return $this->writeTarget('text', $carve);
    }

    public function toMarkdown(string $carve): string
    {
        return $this->writeTarget('markdown', $carve);
    }

    public function toAnsi(string $carve): string
    {
        return $this->writeTarget('ansi', $carve);
    }

    /**
     * @param string $format
     * @param string $source
     * @param array<string, mixed>|null $options
     *
     * @throws \InvalidArgumentException
     */
    private function writeTarget(string $format, string $source, ?array $options = null): string
    {
        $target = $format === 'text' && !$this->writers->has('text') ? 'plain' : $format;
        if (!$this->writers->has($target)) {
            throw new InvalidArgumentException(sprintf('Carve %s writer not available yet.', $format));
        }
        $options ??= $this->options;
        $tree = Carve::parse($source, $this->parseOptions($options));

        $writerOptions = $target === $format && !in_array($target, ['markdown', 'plain', 'ansi'], true)
            ? $this->typedOptions($options)
            : new Options(
                smartTypography: $options['smartTypography'] ?? true,
                strictLosses: $options['strictLosses'] ?? false,
                urlPolicy: $this->typedUrlPolicy($options['urlPolicy'] ?? []),
                // C2-H-209: only Markdown export reads headingShift.
                headingShift: $target === 'markdown' ? ($options['headingShift'] ?? 0) : OptionDefault::Unset,
            );

        return Carve::writeTo($target, $tree, $writerOptions, $this->writers);
    }

    public function parse(string $carve): Document
    {
        return Carve::parse($carve, $this->parseOptions());
    }
}
