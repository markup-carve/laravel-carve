<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use Composer\InstalledVersions;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Include\IncludeDependency;
use MarkupCarve\Carve\Options;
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
        $social = is_array($options['social'] ?? null) ? $options['social'] : [];
        if (isset($options['includes']) || isset($social['resolveMention']) || isset($social['resolveTag'])) {
            // What a resolver answers may change while the Carve source remains identical.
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
        $ownRef = InstalledVersions::isInstalled('markup-carve/laravel-carve')
            ? InstalledVersions::getReference('markup-carve/laravel-carve') : null;
        $this->cacheSignature = hash('xxh3', Carve::class . $engineRef . $ownRef . $state . $cacheVersion);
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
                $own = $definition->renderer ?? (($options['mode'] ?? null) === 'static' ? $definition->buildTimeRenderer : null);
                if ($own === null && ($definition->name === 'carve.toc' || $definition->name === 'carve.tocPlacement')) {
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
     * @param array<string, mixed> $options
     *
     * @return array{array<string, mixed>, \MarkupCarve\LaravelCarve\Service\IncludeSnapshot|null}
     */
    private static function withSnapshot(array $options): array
    {
        $includes = (new HostOptions($options))->includes();
        if ($includes === null || !is_array($options['includes'])) {
            return [$options, null];
        }
        $snapshot = new IncludeSnapshot($includes->resolver);
        $options['includes']['resolver'] = $snapshot;

        return [$options, $snapshot];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveRenderError For a render loss under `strictLosses`.
     *
     * @return array{\MarkupCarve\Carve\RenderResult, list<array{level: int, text: string, html: string, id: string}>}
     */
    private static function renderSource(string $source, array $options): array
    {
        $options = self::withTocRenderers($options);
        // The view holds the included content and the shifted levels, and the page render raises the losses.
        $single = ['sections' => false] + array_diff_key($options, ['includes' => 0, 'headingShift' => 0, 'strictLosses' => 0]);
        $outline = new HeadingOutline((new HostOptions($single))->render());
        $extensions = $options['extensions'] ?? [];
        if (is_array($extensions)) {
            $options['extensions'] = [$outline->extension(), ...$extensions];
        }
        $renderOptions = (new HostOptions($options))->render();
        $result = Carve::renderWithDocumentTransforms($source, self::transforms($options), $renderOptions);
        if ($renderOptions->strictLosses) {
            // Unlike `Carve::render()`, the call above reports losses without refusing them.
            $losses = array_values(array_filter(
                $result->diagnostics,
                static fn (Diagnostic $diagnostic): bool => $diagnostic->channel === Channel::RenderLoss,
            ));
            if ($losses !== []) {
                throw new CarveRenderError($losses);
            }
        }

        return [$result, $outline->of($result->html)];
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
     * A converter that puts the prefix in front of every id and in-page link of its HTML, for texts that share a page.
     */
    public function withIdPrefix(string $idPrefix): static
    {
        if ($idPrefix === ($this->options['idPrefix'] ?? '')) {
            return $this;
        }
        $converter = clone $this;
        $converter->writers = clone $this->writers;
        $converter->options['idPrefix'] = $idPrefix;
        $converter->cacheSignature = hash('xxh3', $this->cacheSignature . $idPrefix);

        return $converter;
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
        [$options, $includes] = self::withSnapshot($this->options);
        [$result, $toc] = self::renderSource($carve, $options);
        $frontmatter = $this->frontmatter(Carve::parse($carve, $this->parseOptions($options)));
        $rendered = new RenderedCarve(
            $carve,
            $result->html,
            $toc,
            $frontmatter,
            warnings: $this->warnings($result->diagnostics, $carve, $includes),
            suppressedWarnings: $result->suppressedDiagnostics,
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
        $key = $this->cachePrefix . '_file_' . $this->cacheSignature . '_' . hash('xxh3', $realPath . $source);
        $cached = $this->cache?->get($key);
        if (
            is_array($cached) && isset($cached['states'], $cached['rendered'])
            && $cached['states'] === $this->dependencyStates(array_map(strval(...), array_keys($cached['states'])))
        ) {
            return $cached['rendered'];
        }

        [$options, $includes] = self::withSnapshot($this->fileOptions($realPath));
        [$result, $toc] = self::renderSource($source, $options);
        $parseOptions = $this->parseOptions($options);
        $tree = Carve::parse($source, $parseOptions);
        $entries = $this->includeRoot === null || isset($this->options['includes'])
            ? [] : Carve::includeDependencies($tree, $parseOptions);
        $dependencies = [];
        $targets = [];
        foreach ($entries as $entry) {
            $dependencies[] = ['path' => $this->dependencyIdentity($entry, $realPath), 'resolved' => $entry->read];
            $targets[] = $this->dependencyPath($entry, $realPath);
        }
        $warnings = $this->warnings($result->diagnostics, $source, $includes, $realPath);
        foreach ($warnings as $warning) {
            $this->logger?->warning('Carve diagnostic: {message}', $warning);
        }
        $frontmatter = $this->frontmatter($tree);
        $rendered = new RenderedCarve(
            $source,
            $result->html,
            $toc,
            $frontmatter,
            warnings: $warnings,
            dependencies: $dependencies,
            suppressedWarnings: $result->suppressedDiagnostics,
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
            $options['includes'] = ['resolver' => FileResolver::forRoot($this->includeRoot), 'file' => $this->containedIdentity($path)];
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
        return (new HostOptions($options ?? $this->options))->parse();
    }

    /**
     * @return array{format: string, content: string}|null
     */
    private function frontmatter(Document $tree): ?array
    {
        $frontmatter = null;
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof Frontmatter) {
                $frontmatter = [
                    'format' => $node->format,
                    'content' => $node->value,
                ];
            }
        }

        return $frontmatter;
    }

    /**
     * The reported path of a dependency. An unread `..` path is named from the root, or masked when it leaves it.
     */
    private function dependencyIdentity(IncludeDependency $entry, string $file): string
    {
        if ($entry->file !== null || str_starts_with($entry->path, '/') || !in_array('..', explode('/', $entry->path), true)) {
            return $this->containedIdentity($entry->file ?? $entry->path);
        }
        $segments = [];
        foreach (explode('/', dirname($this->containedIdentity($entry->from ?? $file)) . '/' . $entry->path) as $segment) {
            if ($segment === '..') {
                if ($segments === []) {
                    return self::OUTSIDE_ROOT;
                }
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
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
     * @param \MarkupCarve\LaravelCarve\Service\IncludeSnapshot|null $includes
     * @param string|null $sourcePath
     *
     * @return list<array<string, mixed>>
     */
    private function warnings(array $diagnostics, string $source, ?IncludeSnapshot $includes, ?string $sourcePath = null): array
    {
        $entry = $sourcePath === null ? null : $this->containedIdentity($sourcePath);
        $positions = [];
        $warnings = [];
        foreach ($diagnostics as $diagnostic) {
            $file = $diagnostic->file ?? '';
            $identity = $diagnostic->file === null ? $entry : $this->containedIdentity($diagnostic->file);
            $positions[$file] ??= new SourcePositions(
                $identity === $entry ? $source : $includes?->text($file) ?? $source,
            );
            $warnings[] = [
                'rule' => $diagnostic->code->value,
                'message' => $diagnostic->message,
                'file' => $identity,
                ...$positions[$file]->at($diagnostic->range->startOffset ?? 0),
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
            ? (new HostOptions($options))->render()
            : (new HostOptions($options))->writer($target);

        return Carve::writeTo($target, $tree, $writerOptions, $this->writers);
    }

    public function parse(string $carve): Document
    {
        return Carve::parse($carve, $this->parseOptions());
    }
}
