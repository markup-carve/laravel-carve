<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests\Service;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\LaravelCarve\Service\CarveConverter;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CarveConverterTest extends TestCase
{
    public function testCustomIncludeResolverBypassesCache(): void
    {
        $text = 'First';
        $resolver = static function (array $request) use (&$text): array {
            return ['text' => $text, 'id' => 'store:page'];
        };
        $converter = new CarveConverter(
            options: ['includes' => ['resolver' => $resolver]],
            cache: new Repository(new ArrayStore()),
        );

        self::assertStringContainsString('First', $converter->toHtml('{{ page.crv }}'));
        $text = 'Second';
        self::assertStringContainsString('Second', $converter->toHtml('{{ page.crv }}'));
    }

    public function testTocKeepsInlineHeadingHtml(): void
    {
        $heading = (new CarveConverter())->render('# Hello *world*')->toc()[0];
        self::assertSame('Hello world', $heading['text']);
        self::assertSame('Hello <strong>world</strong>', $heading['html']);
    }

    public function testRootDirectoryIsAValidIncludeRoot(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'laravel-carve-root-');
        $child = tempnam(sys_get_temp_dir(), 'laravel-carve-child-');
        self::assertIsString($file);
        self::assertIsString($child);
        file_put_contents($file, '{{ ' . $child . " }}\n");
        file_put_contents($child, "Root child\n");
        try {
            $converter = new CarveConverter(includeRoot: '/');
            $result = $converter->renderFile($file);
            self::assertStringContainsString('Root child', $result->html);
            self::assertSame([['path' => ltrim($child, '/'), 'resolved' => true]], $result->dependencies);
        } finally {
            unlink($file);
            unlink($child);
        }
    }

    public function testMissingAbsoluteIncludeInvalidatesCacheWhenItAppears(): void
    {
        $root = sys_get_temp_dir() . '/laravel-carve-' . bin2hex(random_bytes(6));
        mkdir($root);
        $target = $root . '/later.crv';
        $main = $root . '/main.crv';
        file_put_contents($main, '{{ ' . $target . " }}\n");
        $converter = new CarveConverter(cache: new Repository(new ArrayStore()), includeRoot: $root);
        try {
            self::assertStringContainsString('{{ ', $converter->toHtmlFile($main));
            file_put_contents($target, "ARRIVED\n");
            self::assertStringContainsString('ARRIVED', $converter->toHtmlFile($main));
        } finally {
            unlink($main);
            if (is_file($target)) {
                unlink($target);
            }
            rmdir($root);
        }
    }

    public function testFileIncludesAreContainedReportedAndLoggedSafely(): void
    {
        $root = sys_get_temp_dir() . '/laravel-carve-' . bin2hex(random_bytes(6));
        mkdir($root . '/chapters', 0777, true);
        file_put_contents($root . '/main.crv', "{{ chapters/one.crv }}\n");
        file_put_contents($root . '/chapters/one.crv', "Included.\n");
        try {
            $result = (new CarveConverter(includeRoot: $root, logger: new NullLogger()))
                ->toHtmlFileWithReport($root . '/main.crv');
            self::assertStringContainsString('Included.', $result['value']);
            self::assertSame([['path' => 'chapters/one.crv', 'resolved' => true]], $result['dependencies']);
        } finally {
            unlink($root . '/chapters/one.crv');
            unlink($root . '/main.crv');
            rmdir($root . '/chapters');
            rmdir($root);
        }
    }

    public function testFileCacheChangesWhenIncludedFileChanges(): void
    {
        $root = sys_get_temp_dir() . '/laravel-carve-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ child.crv }}\n");
        file_put_contents($root . '/child.crv', "FIRST\n");
        $converter = new CarveConverter(cache: new Repository(new ArrayStore()), includeRoot: $root);
        try {
            self::assertStringContainsString('FIRST', $converter->toHtmlFile($root . '/main.crv'));
            file_put_contents($root . '/child.crv', "SECOND\n");
            self::assertStringContainsString('SECOND', $converter->toHtmlFile($root . '/main.crv'));
        } finally {
            unlink($root . '/child.crv');
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testTraversalAndSymlinkEscapeStayLiteralAndReportNoPath(): void
    {
        $root = sys_get_temp_dir() . '/laravel-carve-' . bin2hex(random_bytes(6));
        $outside = tempnam(sys_get_temp_dir(), 'laravel-carve-secret-');
        mkdir($root);
        file_put_contents($outside, "SECRET\n");
        symlink($outside, $root . '/linked.crv');
        file_put_contents($root . '/main.crv', '{{ ../' . basename($outside) . " }}\n\n{{ linked.crv }}\n");
        try {
            $result = (new CarveConverter(includeRoot: $root))->toHtmlFileWithReport($root . '/main.crv');
            self::assertStringNotContainsString('SECRET', $result['value']);
            // The traversal names a path outside the root and is masked; the
            // symlink names one inside it, so its own spelling says which
            // directive was refused.
            self::assertSame(
                [
                    ['path' => CarveConverter::OUTSIDE_ROOT, 'resolved' => false],
                    ['path' => 'linked.crv', 'resolved' => false],
                ],
                $result['dependencies'],
            );
            // C2-A-173: both parse and render-loss channels report each refused include.
            self::assertCount(4, $result['warnings']);
            foreach ($result['warnings'] as $warning) {
                self::assertContains($warning['rule'], ['include-unresolved', 'include-outside-root', 'include-not-found']);
                self::assertSame(['rule', 'message', 'file', 'line', 'column'], array_keys($warning));
                self::assertSame('main.crv', $warning['file']);
                // The resolver's own message embeds the canonical root; it
                // rides the engine's `detail` channel and is never reported.
                self::assertStringNotContainsString($root, serialize($warning));
                self::assertStringNotContainsString($outside, serialize($warning));
            }
        } finally {
            unlink($root . '/linked.crv');
            unlink($root . '/main.crv');
            unlink($outside);
            rmdir($root);
        }
    }

    public function testAnAbsoluteIncludePathIsRefusedAndMasked(): void
    {
        $root = sys_get_temp_dir() . '/laravel-carve-' . bin2hex(random_bytes(6));
        $outside = tempnam(sys_get_temp_dir(), 'laravel-carve-secret-');
        mkdir($root);
        file_put_contents($outside, "SECRET\n");
        file_put_contents($root . '/main.crv', '{{ ' . $outside . " }}\n");
        try {
            $result = (new CarveConverter(includeRoot: $root))->toHtmlFileWithReport($root . '/main.crv');
            self::assertStringNotContainsString('SECRET', $result['value']);
            self::assertSame([['path' => CarveConverter::OUTSIDE_ROOT, 'resolved' => false]], $result['dependencies']);
        } finally {
            unlink($root . '/main.crv');
            unlink($outside);
            rmdir($root);
        }
    }

    public function testANestedRelativeIncludeResolvesAgainstItsOwnParent(): void
    {
        $root = sys_get_temp_dir() . '/laravel-carve-' . bin2hex(random_bytes(6));
        mkdir($root . '/chapters/parts', 0777, true);
        file_put_contents($root . '/chapters/main.crv', "{{ one.crv }}\n");
        file_put_contents($root . '/chapters/one.crv', "{{ parts/deep.crv }}\n");
        file_put_contents($root . '/chapters/parts/deep.crv', "DEEP\n");
        try {
            $result = (new CarveConverter(includeRoot: $root))->toHtmlFileWithReport($root . '/chapters/main.crv');
            self::assertStringContainsString('DEEP', $result['value']);
            self::assertSame(
                [
                    ['path' => 'chapters/one.crv', 'resolved' => true],
                    ['path' => 'chapters/parts/deep.crv', 'resolved' => true],
                ],
                $result['dependencies'],
            );
        } finally {
            unlink($root . '/chapters/parts/deep.crv');
            unlink($root . '/chapters/one.crv');
            unlink($root . '/chapters/main.crv');
            rmdir($root . '/chapters/parts');
            rmdir($root . '/chapters');
            rmdir($root);
        }
    }

    public function testAnUnsetRootLeavesAFileRenderLiteral(): void
    {
        $root = sys_get_temp_dir() . '/laravel-carve-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ child.crv }}\n");
        file_put_contents($root . '/child.crv', "SECRET\n");
        try {
            $result = (new CarveConverter())->toHtmlFileWithReport($root . '/main.crv');
            self::assertStringNotContainsString('SECRET', $result['value']);
            self::assertStringContainsString('{{ child.crv }}', $result['value']);
            self::assertSame([], $result['dependencies']);
        } finally {
            unlink($root . '/child.crv');
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testCreatingAMissingIncludeTargetInvalidatesTheCachedRender(): void
    {
        $root = sys_get_temp_dir() . '/laravel-carve-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ later.crv }}\n");
        $converter = new CarveConverter(cache: new Repository(new ArrayStore()), includeRoot: $root);
        try {
            self::assertStringContainsString('{{ later.crv }}', $converter->toHtmlFile($root . '/main.crv'));
            file_put_contents($root . '/later.crv', "ARRIVED\n");
            self::assertStringContainsString('ARRIVED', $converter->toHtmlFile($root . '/main.crv'));
        } finally {
            unlink($root . '/later.crv');
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testStringRenderLeavesIncludesLiteralAndRelativeRootIsRejected(): void
    {
        self::assertStringContainsString('{{ child.crv }}', (new CarveConverter())->toHtml('{{ child.crv }}'));
        // `src` exists relative to the working directory, so a root that gets
        // canonicalized first would be accepted here.
        self::assertDirectoryExists(getcwd() . '/src');
        $this->expectException(InvalidArgumentException::class);
        new CarveConverter(includeRoot: 'src');
    }

    public function testToHtml(): void
    {
        $converter = new CarveConverter();

        $html = $converter->toHtml('Hello *world*!');

        $this->assertStringContainsString('<strong>world</strong>', $html);
    }

    public function testToHtmlWithEmphasis(): void
    {
        $converter = new CarveConverter();

        $html = $converter->toHtml('Hello /world/!');

        $this->assertStringContainsString('<em>world</em>', $html);
    }

    public function testToText(): void
    {
        self::assertSame("Hello world!\n", (new CarveConverter())->toText('Hello *world*!'));
    }

    public function testSafeModeEnabledByDefault(): void
    {
        $converter = new CarveConverter();

        $html = $converter->toHtml('[Click me](javascript:alert("xss"))');

        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function testSafeModeDisabled(): void
    {
        $converter = new CarveConverter(options: ['rawHtml' => true]);

        $html = $converter->toHtml('[Click me](javascript:alert(1))');

        // Carve's URL scheme denylist is normative (spec SS25): even with
        // safe mode off, a javascript: destination renders as an empty href.
        $this->assertStringContainsString('href=""', $html);
    }

    public function testConfiguredSymbolIsAppliedAndUnmappedSymbolRemainsLiteral(): void
    {
        $converter = new CarveConverter(options: [

            'symbols' => [
                'mark' => '<span class="mark">M</span>',
            ],
        ]);

        $html = $converter->toHtml(':mark: :unknown:');

        $this->assertStringContainsString('<span class="mark">M</span>', $html);
        $this->assertStringContainsString(':unknown:', $html);
    }

    public function testSourceLinesCanBeEnabled(): void
    {
        $html = (new CarveConverter(options: ['sourceLines' => true]))->toHtml("# Heading\n\nParagraph");

        $this->assertStringContainsString('data-source-line="1"', $html);
        $this->assertStringContainsString('data-source-line="3"', $html);
    }

    public function testSourceLinesAreDisabledByDefault(): void
    {
        $html = (new CarveConverter())->toHtml('# Heading');

        $this->assertStringNotContainsString('data-source-line=', $html);
    }

    public function testToMarkdownRendersMarkdown(): void
    {
        self::assertSame("**bold**\n", (new CarveConverter())->toMarkdown('*bold*'));
    }

    public function testToAnsiRendersTerminalOutput(): void
    {
        self::assertStringContainsString('bold', (new CarveConverter())->toAnsi('*bold*'));
    }

    public function testParseReturnsDocument(): void
    {
        $converter = new CarveConverter();

        $document = $converter->parse('# Heading');

        // C2-A-021: Carve returns the schema Node tree.
        $this->assertInstanceOf(Document::class, $document);
        $this->assertSame(NodeType::Document, $document->type());
    }

    /**
     * Two named profiles share one cache store. Before the key carried a
     * converter signature, the first render of a given source won and served
     * its HTML to the other profile - so an admin profile with safe mode off
     * could hand raw HTML to the comment profile that had asked for safe mode.
     */
    public function testCacheDoesNotLeakBetweenConvertersWithDifferentSettings(): void
    {
        $cache = new Repository(new ArrayStore());
        $source = 'a `<b>raw</b>`{=html} span';

        $safe = new CarveConverter(options: ['rawHtml' => false], cache: $cache);
        $unsafe = new CarveConverter(options: ['rawHtml' => true], cache: $cache);

        $this->assertStringNotContainsString('<b>raw</b>', $safe->toHtml($source));
        $this->assertStringContainsString('<b>raw</b>', $unsafe->toHtml($source));
    }

    public function testCacheDoesNotLeakBetweenConvertersWithDifferentSymbols(): void
    {
        $cache = new Repository(new ArrayStore());

        $rocket = new CarveConverter(options: ['symbols' => ['x' => 'ROCKET']], cache: $cache);
        $tada = new CarveConverter(options: ['symbols' => ['x' => 'TADA']], cache: $cache);

        $this->assertStringContainsString('ROCKET', $rocket->toHtml('see :x: here'));
        $this->assertStringContainsString('TADA', $tada->toHtml('see :x: here'));
    }

    public function testBuildTimeTocRendererIsUsedInStaticMode(): void
    {
        $toc = Name::TableOfContents->create([])->definitions()[0]
            ->withBuildTimeRenderer(static fn (): Element => new Element('nav', [], [new Text('Static')]));

        self::assertStringContainsString('<nav>Static</nav>', (new CarveConverter(['mode' => 'static', 'extensions' => [$toc]]))->toHtml('= A'));
        self::assertStringContainsString('<nav class="toc"', (new CarveConverter(['extensions' => [$toc]]))->toHtml('= A'));
    }

    public function testMarkdownRoundtripKeepsAdmonitions(): void
    {
        $source = "::: note\nBring water.\n:::\n";
        $converter = new CarveConverter(['roundtrip' => true]);

        $markdown = $converter->toMarkdown($source);
        self::assertSame("<!-- carve: ::: note -->\nBring water.\n\n<!-- carve: ::: -->\n", $markdown);
        self::assertSame($source, (new CarveManager([]))->fromMarkdown($markdown));
        self::assertSame((new CarveConverter())->toText($source), $converter->toText($source));
        self::assertSame((new CarveConverter())->toAnsi($source), $converter->toAnsi($source));
    }

    public function testASocialResolverBypassesCache(): void
    {
        DailyUrls::$day = 'monday';
        $converter = new CarveConverter(['social' => ['resolveMention' => new DailyUrls()]], new Repository(new ArrayStore()), cacheVersion: '1');
        self::assertStringContainsString('href="/monday/Ada"', $converter->toHtml('@Ada'));
        DailyUrls::$day = 'tuesday';
        self::assertStringContainsString('href="/tuesday/Ada"', $converter->toHtml('@Ada'));
    }
}
