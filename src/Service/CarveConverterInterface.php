<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use MarkupCarve\Carve\Ast\Node\Document;

interface CarveConverterInterface
{
    /**
     * Convert Carve markup to HTML.
     */
    public function toHtml(string $carve): string;

    /**
     * @return array{value: string, warnings: list<array<string, mixed>>, dependencies: list<array{path: string, resolved: bool}>, suppressedWarnings: int}
     */
    public function toHtmlFileWithReport(string $path): array;

    public function toHtmlFile(string $path): string;

    /**
     * Convert Carve markup to plain text.
     */
    public function toText(string $carve): string;

    /**
     * Render Carve markup as Markdown.
     */
    public function toMarkdown(string $carve): string;

    /**
     * Render Carve markup as ANSI terminal output.
     */
    public function toAnsi(string $carve): string;

    /**
     * Parse Carve markup into an AST document.
     */
    public function parse(string $carve): Document;
}
