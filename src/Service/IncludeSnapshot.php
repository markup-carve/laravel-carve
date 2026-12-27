<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use Closure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;

/**
 * Answers a repeated include request from memory, so the HTML and the metadata of one render see the same content.
 *
 * @internal
 */
final class IncludeSnapshot implements IncludeResolver
{
    /**
     * @var array<string, \MarkupCarve\Carve\Include\IncludeResponse>
     */
    private array $responses = [];

    /**
     * @var array<string, string>
     */
    private array $texts = [];

    public function __construct(private readonly IncludeResolver|Closure $resolver)
    {
    }

    public function resolve(IncludeRequest $request): IncludeResponse
    {
        $key = serialize($request);
        if (!isset($this->responses[$key])) {
            $response = $this->resolver instanceof IncludeResolver
                ? $this->resolver->resolve($request)
                : ($this->resolver)($request);
            $this->responses[$key] = $response;
            if ($response->id !== null && $response->text !== null) {
                $this->texts[$response->id] ??= $response->text;
            }
        }

        return $this->responses[$key];
    }

    /**
     * The source a file id was read as, or null for an id this render did not read.
     */
    public function text(string $id): ?string
    {
        return $this->texts[$id] ?? null;
    }
}
