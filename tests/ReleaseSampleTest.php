<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests;

use MarkupCarve\Carve\Carve as Engine;
use MarkupCarve\LaravelCarve\Facades\Carve;
use MarkupCarve\LaravelCarve\Tiptap\TiptapConverter;

final class ReleaseSampleTest extends TestCase
{
    public function testPublishedEngineThroughLaravelFacadeAndEditorBridge(): void
    {
        $source = "= Release heading\n\n|= Name |= Qty |\n| Apples | 2 |\n\n"
            . "[link](https://example.test) --> <==> <=>\n\n"
            . "```php\necho 1;\n```\n\n```js\nconst x = 1;\n```\n\n```carve\n= Nested\n```\n";
        $rendered = Carve::render($source);

        self::assertStringContainsString('id="Release-heading"', $rendered->html);
        self::assertStringContainsString('<table>', $rendered->html);
        self::assertStringContainsString('href="https://example.test"', $rendered->html);
        self::assertStringContainsString('→', $rendered->html);
        self::assertStringContainsString('⇔', $rendered->html);
        self::assertStringContainsString('&lt;=&gt;', $rendered->html);
        foreach (['php', 'js', 'carve'] as $language) {
            self::assertStringContainsString('language-' . $language, $rendered->html);
        }

        $tree = Carve::parse($source);
        $encoded = json_decode(Engine::encodeTree($tree), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($encoded);
        self::assertSame('3.0', $encoded['astVersion']);
        self::assertIsArray($encoded['children']);
        self::assertIsArray($encoded['children'][0]);
        self::assertSame('Release-heading', $encoded['children'][0]['generatedId']);

        $editor = app(TiptapConverter::class);
        $editorDocument = $editor->fromCarve('= Release heading');
        self::assertSame("= Release heading\n", $editor->toCarve($editorDocument));
    }
}
