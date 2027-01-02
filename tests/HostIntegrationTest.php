<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve as Engine;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;
use MarkupCarve\LaravelCarve\Casts\AsCarve;
use MarkupCarve\LaravelCarve\Casts\AsCarveDocument;
use MarkupCarve\LaravelCarve\Facades\Carve;
use MarkupCarve\LaravelCarve\RenderedCarve;
use MarkupCarve\LaravelCarve\Service\CarveConverter;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use MarkupCarve\LaravelCarve\Service\ExtensionFactory;
use MarkupCarve\LaravelCarve\Service\SourcePositions;
use PHPUnit\Framework\Attributes\DataProvider;

class HostIntegrationTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            foreach (['/docs/*', '/*'] as $pattern) {
                foreach (glob($directory . $pattern) ?: [] as $path) {
                    is_dir($path) ? rmdir($path) : unlink($path);
                }
            }
            rmdir($directory);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, string> $files
     */
    private function directory(array $files): string
    {
        $directory = sys_get_temp_dir() . '/laravel-carve-host-' . bin2hex(random_bytes(6));
        mkdir($directory . '/docs', 0777, true);
        $this->directories[] = $directory;
        foreach ($files as $name => $content) {
            file_put_contents($directory . '/' . $name, $content);
        }

        return $directory;
    }

    public function testAnAssignedObjectIsReadThroughTheProfileOfTheAttribute(): void
    {
        $model = new class extends Model {
            /**
             * @var array<string, string>
             */
            protected $casts = ['body' => AsCarve::class . ':comment'];
        };
        $model->setAttribute('body', Carve::render('`<b>Label</b>`{=html}', 'trusted'));
        $body = $model->getAttribute('body');
        self::assertInstanceOf(RenderedCarve::class, $body);
        self::assertStringNotContainsString('<b>', $body->html);
        self::assertSame($body, $model->getAttribute('body'));

        $model->setAttribute('body', Str::of('*Big*'));
        $body = $model->getAttribute('body');
        self::assertInstanceOf(RenderedCarve::class, $body);
        self::assertSame('<p><strong>Big</strong></p>', $body->html);
    }

    public function testExportsFollowTheProfile(): void
    {
        self::assertSame("\\# H\n", Carve::toMarkdown('= H', 'comment'));

        $directory = $this->directory(['main.crv' => "{{ child.crv }}\n", 'child.crv' => "SECRET\n"]);
        config()->set('carve.include_root', $directory);
        foreach (['text', 'markdown', 'ansi'] as $format) {
            self::assertSame(0, Artisan::call('carve:render', [
                'path' => $directory . '/main.crv',
                '--profile' => 'comment',
                '--format' => $format,
            ]));
            self::assertStringNotContainsString('SECRET', Artisan::output(), $format);
        }
    }

    public function testExportsUseSocialLinksAndExtensionExporters(): void
    {
        $converter = new CarveConverter(['social' => ['mentionUrl' => '/u/{name}', 'tagUrl' => '/t/{name}']]);
        self::assertSame("Hi [@ada](/u/ada) [#hello](/t/hello)\n", $converter->toMarkdown('Hi @ada #hello'));
        self::assertSame("Hi @ada #hello\n", $converter->toText('Hi @ada #hello'));

        $definition = Name::Mermaid->create([])->definitions()[0];
        foreach (ExportTarget::cases() as $target) {
            $definition = $definition->withExporter($target, static fn (): string => 'Diagram');
        }
        $converter = new CarveConverter(['extensions' => [$definition]]);
        $source = "```mermaid\nA-->B\n```\n";
        self::assertSame('Diagram', trim($converter->toText($source)));
        self::assertSame('Diagram', trim($converter->toMarkdown($source)));
        self::assertSame('Diagram', trim($converter->toAnsi($source)));
    }

    public function testStrictLossesRefuseTheRender(): void
    {
        $directory = $this->directory(['main.crv' => "| a | b |\n"]);
        config()->set('carve.converters.comment.strict_losses', true);
        self::assertSame(1, Artisan::call('carve:render', ['path' => $directory . '/main.crv', '--profile' => 'comment']));

        $this->expectException(CarveRenderError::class);
        (new CarveConverter(['profile' => 'comment', 'strictLosses' => true]))->toHtml('| a | b |');
    }

    public function testCommandsPrintDocumentContentUnchanged(): void
    {
        $source = "```\n<info>OK</info>\n```\n\n\\</#id>\n";
        $directory = $this->directory([
            'doc.crv' => $source,
            'doc.html' => '<pre><code>&lt;info&gt;OK&lt;/info&gt;</code></pre>',
            'lint.crv' => "{{ <info>x</info>.crv }}\n",
        ]);
        self::assertSame(0, Artisan::call('carve:fmt', ['paths' => [$directory . '/doc.crv']]));
        self::assertSame($source, Artisan::output());
        self::assertSame(0, Artisan::call('carve:convert', ['path' => $directory . '/doc.html']));
        self::assertStringContainsString('<info>OK</info>', Artisan::output());
        self::assertSame(0, Artisan::call('carve:render', ['path' => $directory . '/doc.crv', '--format' => 'text']));
        self::assertStringContainsString('<info>OK</info>', Artisan::output());
        self::assertSame(1, Artisan::call('carve:lint', ['paths' => [$directory . '/lint.crv']]));
        self::assertStringContainsString('<info>x</info>.crv', Artisan::output());
    }

    public function testTiptapSerializationKeepsEmptyObjects(): void
    {
        $json = '{"type":"doc","content":[{"type":"paragraph","attrs":{}},{"type":"paragraph","content":[]}]}';
        $model = new class extends Model {
            /**
             * @var array<string, string>
             */
            protected $casts = ['editor' => AsCarveDocument::class];
        };
        $model->setAttribute('editor', $json);
        self::assertSame('{"editor":' . $json . '}', $model->toJson());
        self::assertSame($json, json_encode($model->getAttribute('editor')));
        self::assertSame('paragraph', $model->toArray()['editor']['content'][0]['type']);
        $model->setAttribute('editor', null);
        self::assertSame('{"editor":null}', $model->toJson());
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param list<array{level: int, text: string, html: string, id: string}> $expected
     */
    #[DataProvider('headings')]
    public function testTocMatchesTheRenderedHeadings(string $source, array $options, array $expected): void
    {
        self::assertSame($expected, (new CarveConverter($options))->render($source)->toc());
    }

    /**
     * @return array<string, array{string, array<string, mixed>, list<array{level: int, text: string, html: string, id: string}>}>
     */
    public static function headings(): array
    {
        $entry = static fn (string $text, string $html, string $id): array => ['level' => 1, 'text' => $text, 'html' => $html, 'id' => $id];
        $note = static fn (int $n): string => sprintf('<a id="fnref%1$d" href="#fn%1$d" role="doc-noteref"><sup>%1$d</sup></a>', $n);
        $see = $entry('See One', 'See <strong><a href="#One">One</a></strong>', 'See');
        $notes = "= A[^a]\n\n= B[^b]\n\n[^a]: alpha\n\n[^b]: beta";

        return [
            'explicit id and code' => ["{#mine}\n= My `code`", [], [$entry('My code', 'My <code>code</code>', 'mine')]],
            'footnote numbers' => [$notes, [], [$entry('A', 'A' . $note(1), 'A'), $entry('B', 'B' . $note(2), 'B')]],
            'inline footnote' => ['= Intro^[Note text]', [], [$entry('Intro', 'Intro' . $note(1), 'Intro')]],
            'cross-reference' => ["{title=\"a > b\"}\n= One\n\n= See *</#One>*", [], [$entry('One', 'One', 'One'), $see]],
            'link before a cross-reference' => [
                "= One\n\n= [foo](#One) </#One>", [], [
                    $entry('One', 'One', 'One'),
                    $entry('foo One', '<a href="#One">foo</a> <a href="#One">One</a>', 'foo'),
                ],
            ],
            'repeated id' => ["{#a}\n= One\n\n{#a}\n= Two", [], [$entry('One', 'One', 'a'), $entry('Two', 'Two', 'a')]],
            'no ids' => ["= One\n\n= /Two/", ['headingIds' => 'off'], [$entry('One', 'One', ''), $entry('Two', '<em>Two</em>', '')]],
            'raw heading beside a heading without id' => [
                "```=html\n<h1>Raw</h1>\n```\n\n= /Two/",
                ['headingIds' => 'off', 'rawHtml' => true],
                [$entry('Two', '<em>Two</em>', '')],
            ],
            'snippet in a heading' => [
                '{$name}: Carve' . "\n\n" . '= Hello {{ $name }}', [], [
                    $entry('Hello Carve', 'Hello Carve', 'Hello-Carve'),
                ],
            ],
            'image link before a cross-reference' => [
                "{#a}\n= One\n\n{#b}\n= </#a> [![pic](u)](#a) </#a>", [], [
                    $entry('One', 'One', 'a'),
                    $entry('One pic One', '<a href="#a">One</a> <a href="#a"><img src="u" alt="pic"></a> <a href="#a">One</a>', 'b'),
                ],
            ],
            'note heading without ids' => [
                "= /Title/\n\nSee[^a]\n\n[^a]: = Note", [
                    'headingIds' => 'off',
                ], [
                    $entry('Title', '<em>Title</em>', ''),
                    $entry('Note', 'Note', ''),
                ],
            ],
            'raw element in a heading' => [
                '= A `<textarea>test</textarea>`{=html}', [
                    'rawHtml' => true,
                ], [
                    $entry('A', 'A <textarea>test</textarea>', 'A'),
                ],
            ],
            'unclosed heading in a comment' => [
                "```=html\n<!-- <h1 id=\"x\"> -->\n```\n\n= /One/",
                ['rawHtml' => true],
                [$entry('One', '<em>One</em>', 'One')],
            ],
            'heading in nested templates' => [
                "```=html\n<template><template></template ><h1 id=\"One\">Raw</h1></template>\n```\n\n= /One/",
                ['rawHtml' => true],
                [$entry('One', '<em>One</em>', 'One')],
            ],
            'heading after a raw element' => [
                "```=html\n<script-box></script-box>\n```\n\n= One\n\n```=html\n<script></script>\n```",
                ['rawHtml' => true],
                [$entry('One', 'One', 'One')],
            ],
            'cross-reference before a note' => [
                "{#a}\n= One\n\n= See </#a>^[Note]", [], [
                    $entry('One', 'One', 'a'),
                    $entry('See One', 'See <a href="#a">One</a>' . $note(1), 'See'),
                ],
            ],
            'cross-reference in a link' => [
                "{#a}\n= One\n\n= See [</#a>](u) [foo](#a)", [], [
                    $entry('One', 'One', 'a'),
                    $entry('See One foo', 'See <a href="u">One</a> <a href="#a">foo</a>', 'See-foo'),
                ],
            ],
            'unknown reference named like a note' => [
                '= See^[Note] </#fn1>', [], [$entry('See', 'See' . $note(1) . ' &lt;/#fn1&gt;', 'See')],
            ],
            'link in a comment before an unknown reference' => [
                '= See `<!-- <a href="#x">Raw</a> -->`{=html}</#x>',
                ['rawHtml' => true],
                [$entry('See', 'See <!-- <a href="#x">Raw</a> -->&lt;/#x&gt;', 'See')],
            ],
            'link in a comment' => [
                "{#a}\n= One\n\n= `<!-- <a href=\"#a\">Raw</a> -->`{=html}</#a>", [
                    'rawHtml' => true,
                ], [
                    $entry('One', 'One', 'a'),
                    $entry('One', '<!-- <a href="#a">Raw</a> --><a href="#a">One</a>', 's'),
                ],
            ],
            'link in a comment without ids' => [
                "{#a}\n= One\n\n= Two `<!-- <a href=\"#a\">Raw</a> -->`{=html}</#a>", [
                    'headingIds' => 'off',
                    'rawHtml' => true,
                ], [
                    $entry('One', 'One', 'a'),
                    $entry('Two One', 'Two <!-- <a href="#a">Raw</a> --><a href="#a">One</a>', ''),
                ],
            ],
            'heading in a comment' => [
                "```=html\n<!-- <h1 id=\"Two\">Raw</h1> -->\n```\n\n= /Two/",
                ['rawHtml' => true],
                [$entry('Two', '<em>Two</em>', 'Two')],
            ],
            'plain punctuation' => ['= A -- B', ['smartTypography' => false], [$entry('A -- B', 'A -- B', 'A-B')]],
            'degraded heading' => ['= Hi', ['profile' => 'comment'], []],
        ];
    }

    public function testTocKeepsSectionNumbers(): void
    {
        $result = (new CarveConverter(['extensions' => [Name::HeadingNumbers->create([])]]))->render("= A\n\n= B");
        $html = array_column($result->toc(), 'html');
        self::assertCount(2, $html);
        self::assertNotSame(str_replace('A', 'B', $html[0]), $html[1]);
        foreach ($html as $heading) {
            self::assertStringContainsString('<h1>' . $heading . '</h1>', $result->html);
        }
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param list<string> $texts
     */
    #[DataProvider('unnamedHeadings')]
    public function testTocKeepsTheFootnoteNumbersOfThePage(string $source, array $options, array $texts): void
    {
        $result = (new CarveConverter($options))->render($source);
        self::assertSame($texts, array_column($result->toc(), 'text'));
        foreach ($result->toc() as $entry) {
            self::assertStringContainsString('>' . $entry['html'] . '</h' . $entry['level'] . '>', $result->html);
        }
    }

    /**
     * @return array<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function unnamedHeadings(): array
    {
        $off = ['headingIds' => 'off'];
        $notes = "\n\n[^a]: alpha[^c]\n\n[^b]: beta\n\n[^c]: gamma";
        $part = static fn (array $request): array => ['id' => $request['path'] ?? 'part.crv', 'text' => "Text[^x]\n\n= Part[^a]\n\n[^a]: own\n\n[^x]: other"];
        $details = ['extensions' => (new ExtensionFactory())->create('details')];

        return [
            'no ids' => ["Text[^b]\n\n= One[^a]\n\n> = Two^[own] and[^b]\n\n== Three[^c]" . $notes, $off, ['One', 'Two and', 'Three']],
            'no sections' => ["Text[^b]\n\n= One[^a]" . $notes, $off + ['sections' => false], ['One']],
            'some ids' => ["Text[^b]\n\n= One[^a]\n\n{#two}\n= Two[^c]" . $notes, $off, ['One', 'Two']],
            'included file' => ["= One[^a]\n\n{{ part.crv }}\n\n= Two[^b]" . $notes, $off + ['includes' => ['resolver' => $part]], ['One', 'Part', 'Two']],
            'missing include' => ["Text[^b]\n\n= One[^a]\n\n{{ missing.crv }}" . $notes, $off, ['One']],
            'title with a note' => ["::: note \"T[^b]\"\n= One[^a]\n:::" . $notes, $off, ['One']],
            'note in an extension' => ["::: details \"More\"\nText[^b]\n:::\n\n= One[^a]" . $notes, $off + $details, ['One']],
            'section numbers' => ["> = Nested\n\n= Top[^a]" . $notes, $off + ['extensions' => (new ExtensionFactory())->create('heading_numbers')], ['Nested', 'Top']],
            'profile without headings' => ['= One' . $notes, $off + ['profile' => 'comment'], []],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param list<string> $entries
     */
    #[DataProvider('hiddenHeadings')]
    public function testTocReadsAHeadingBesideRawHtmlOrInANoteFromThePage(string $source, array $options, array $entries): void
    {
        $renders = 0;
        $count = new ExtensionDefinition('test.count', '1', documentTransform: static function (Document $view) use (&$renders): Document {
            $renders++;

            return $view;
        });
        $extensions = [$count, ...(new ExtensionFactory())->create('details'), ...(new ExtensionFactory())->create('tabs')];
        $toc = (new CarveConverter($options + ['headingIds' => 'off', 'rawHtml' => true, 'extensions' => $extensions]))->render($source)->toc();
        $html = preg_replace('~<a id="[^"]*" href="#[^"]*" role="doc-noteref"><sup>(\d+)</sup></a>~', '[$1]', array_column($toc, 'html'));
        self::assertSame($entries, $html);
        self::assertSame(1, $renders);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function hiddenHeadings(): array
    {
        $notes = "\n\n[^a]: alpha[^c]\n\n    = In A[^d]\n\n[^b]: beta\n\n    = In B\n\n[^c]: gamma\n\n[^d]: delta\n\n[^z]: unused\n\n    = Unused";
        $raw = "```=html\n<section id=\"x\">\n<h1>Raw</h1>\n<!-- <h2> -->\n```\n\n";
        $part = static fn (array $request): array => ['id' => $request['path'] ?? 'part.crv', 'text' => "Text[^x]\n\n= Part[^a]\n\n[^a]: own\n\n    = In part\n\n[^x]: other"];

        return [
            'headings in notes' => ["Text[^b]\n\n= One[^a]" . $notes, [], ['One[2]', 'In A[4]', 'In B']],
            'raw headings' => ["Text[^b]\n\n{$raw}= One[^a]\n\n{$raw}== Two[^c]" . $notes, [], ['One[2]', 'Two[3]', 'In A[4]', 'In B']],
            'raw element in a heading' => ["Text[^b]\n\n= One[^a] `<br>`{=html}" . $notes, [], ['One[2] <br>', 'In A[4]', 'In B']],
            'raw heading in a note' => ["Text^[own `<h1>Raw</h1>`{=html}]\n\n= One[^a]\n\n[^a]: alpha", [], ['One[2]']],
            'raw heading in an extension' => ["::: details \"More\"\nText[^b]\n\n{$raw}= In[^c]\n:::\n\n= One[^a]" . $notes, [], ['In[2]', 'One[3]', 'In A[4]', 'In B']],
            'raw heading with the id' => [
                "Text[^b]\n\n```=html\n<h1 id=\"One\">Raw</h1>\n```\n\n= One[^c]\n\n[^b]: beta\n\n[^c]: gamma", ['headingIds' => 'keep-case'], ['One[2]'],
            ],
            'other raw format' => ["Text[^b]\n\n```=latex\n<h1>Raw</h1>\n```\n\n= One[^c]\n\n[^b]: beta\n\n[^c]: gamma", [], ['One[2]']],
            'raw HTML off' => ["Text[^b]\n\n{$raw}= One[^c]\n\n[^b]: beta\n\n[^c]: gamma", ['rawHtml' => false], ['One[2]']],
            'placed notes' => ["= One[^a]\n\n::: footnotes\n:::\n\n= Two[^b]" . $notes, [], ['One[1]', 'Two[2]', 'In A[4]', 'In B']],
            'placed notes with content' => ["::: footnotes\n= Inner\n:::\n\n= One[^a]\n\n[^a]: = Note", [], ['Inner', 'One[1]', 'Note']],
            'profile that escapes raw HTML' => [
                "Text[^b]\n\n```=html\n<h1>x</h1>\n```\n\n= One[^a]\n\n[^a]: alpha\n\n[^b]: beta", ['profile' => 'article'], ['One[2]'],
            ],
            'raw heading in a title' => ["Text[^b]\n\n::: note \"`<h1>Two</h1>`{=html}\"\n= One\n\n= Two[^a]\n:::" . $notes, [], ['One', 'Two[2]', 'In A[4]', 'In B']],
            'unclosed raw heading in a title' => ["::: note \"T `<h1>`{=html}\"\n= One\n:::", [], ['One']],
            'raw heading in the title of a directive' => ["Text[^b]\n\n::: bibliography \"T `<h2>R</h2>`{=html}\"\n= One[^a]\n:::" . $notes, [], ['One[2]', 'In A[4]', 'In B']],
            'unclosed raw heading in the title of a directive' => ["Text[^b]\n\n::: bibliography \"T `<h1>`{=html}\"\n= One[^a]\n:::" . $notes, [], ['One[2]', 'In A[4]', 'In B']],
            'raw heading in the title of the placed notes' => ["Text[^b]\n\n::: footnotes \"T `<h2>R</h2>`{=html}\"\n= One[^a]\n:::\n\n= Two" . $notes, [], ['One[2]', 'Two', 'In A[4]', 'In B']],
            'raw heading in the title of a tab' => [
                "Text[^b]\n\n:::: tabs\n::: tab \"A\"\n= One[^a]\n:::\n::: tab \"T `<h1>`{=html}\"\n= Two[^c]\n:::\n::::" . $notes, [], ['One[2]', 'Two[3]', 'In A[4]', 'In B'],
            ],
            'raw heading in the title of a tab in a static render' => [
                "Text[^b]\n\n:::: tabs\n::: tab \"A\"\n= One[^a]\n:::\n::: tab \"T `<h2>R</h2>`{=html}\"\n= Two[^c]\n:::\n::::" . $notes, ['mode' => 'static'], ['One[2]', 'Two[3]', 'In A[4]', 'In B'],
            ],
            'punctuation and symbols' => [
                "Text[^b]\n\n{$raw}= \"A\" & <B> -- it's C++... €[^a]" . $notes, [], ['“A” &amp; &lt;B&gt; – it’s C++… €[2]', 'In A[4]', 'In B'],
            ],
            'raw heading in a caption' => ["Text[^b]\n\n| `<h1>R</h1>`{=html} |\n^ `<h2>S</h2>`{=html}\n\n== Two[^a]" . $notes, [], ['Two[2]', 'In A[4]', 'In B']],
            'unclosed raw tags' => ["```=html\n" . str_repeat('<div ', 8000) . "\n```\n\n= One", ['headingIds' => 'keep-case'], ['One']],
            'notes of an included file' => [
                "Text[^x]\n\n{{ part.crv }}\n\n= One[^a]\n\n[^a]: outer\n\n    = Outer\n\n[^x]: X\n\n    = In X",
                ['includes' => ['resolver' => $part]],
                ['Part[3]', 'In part', 'One[4]', 'Outer', 'In X'],
            ],
        ];
    }

    public function testTocKeepsTheFootnoteNumbersWhenAnExtensionChangesTheQuotes(): void
    {
        $toc = (new CarveConverter(['headingIds' => 'off', 'rawHtml' => true, 'extensions' => (new ExtensionFactory())->create(['type' => 'smart_quotes', 'locale' => 'de'])]))
            ->render("Text[^b]\n\n```=html\n<h2>Raw</h2>\n```\n\n= \"A\"\n\n= Two[^a]\n\n[^a]: alpha\n\n[^b]: beta")->toc();
        self::assertSame('„A“', $toc[0]['html']);
        self::assertStringContainsString('<sup>2</sup>', $toc[1]['html']);
    }

    public function testTocKeepsTheFootnoteNumbersWhenAHostTransformChangesTheLevels(): void
    {
        $shift = new ExtensionDefinition('test.shift', '1', documentTransform: static fn (Document $view): Document => $view->withChildren(array_map(
            static fn (BlockContent $node): BlockContent => $node instanceof Heading ? $node->withLevel($node->level + 1) : $node,
            $view->children,
        )));
        $result = (new CarveConverter(['headingIds' => 'off', 'extensions' => [$shift]]))
            ->render("Text[^b]\n\n= One[^a]\n\n= Two[^b]\n\n[^a]: alpha\n\n[^b]: beta");
        self::assertCount(2, $result->toc());
        foreach ($result->toc() as $entry) {
            self::assertStringContainsString('<h2>' . $entry['html'] . '</h2>', $result->html);
        }
    }

    public function testAHostTransformThatChangesTheOrderOfTheNotesDoesNotMixUpTheirHeadings(): void
    {
        $drop = new ExtensionDefinition(
            'test.drop',
            '1',
            documentTransform: static fn (Document $view): Document => $view->withChildren(
                $view->children[0] instanceof Paragraph ? array_slice($view->children, 1) : $view->children,
            ),
        );
        $toc = (new CarveConverter(['headingIds' => 'off', 'extensions' => [$drop]]))
            ->render("Draft[^b]\n\nMore[^a] and[^b]\n\n= One\n\n[^a]: alpha\n\n    = In `A`\n\n[^b]: beta\n\n    = In `B`")->toc();
        self::assertSame(['One', 'In <code>A</code>', 'In <code>B</code>'], array_column($toc, 'html'));
        foreach ([['C++', 'C#'], ['Wait…', 'Wait –']] as [$a, $b]) {
            $source = strtr("Draft[^b]\n\nMore[^a] and[^b]\n\n[^a]: alpha\n\n    = {$a}\n\n[^b]: beta\n\n    = {$b}", ['…' => '...', '–' => '--']);
            $toc = (new CarveConverter(['headingIds' => 'off', 'extensions' => [$drop]]))->render($source)->toc();
            self::assertSame([$a, $b], array_column($toc, 'html'));
        }
    }

    public function testAHostTransformThatMovesHeadingsWithRawHtmlDoesNotMixThemUp(): void
    {
        $reverse = new ExtensionDefinition(
            'test.reverse',
            '1',
            documentTransform: static fn (Document $view): Document => $view->withChildren(array_reverse($view->children)),
        );
        $converter = new CarveConverter(['headingIds' => 'off', 'rawHtml' => true, 'extensions' => [$reverse]]);
        foreach ([['One <br>', 'Two <br>'], ['Part 1 <br>', 'Part 10 <br>'], ['<i></i> One', '<i></i> Two'], ['<br><code>a</code>', '<br><code>b</code>']] as $html) {
            $source = array_map(static fn (string $inner): string => '= ' . preg_replace(
                ['~<code>(.)</code>~', '~((?:<(?!code)[^>]+>)+)~'],
                ['``$1``', '`$1`{=html}'],
                $inner,
            ), $html);
            self::assertSame($html, array_column($converter->render(implode("\n\n", $source))->toc(), 'html'));
        }
        self::assertSame('Part 1 <br>', $converter->render("= Part 1 `<br>`{=html}\n\n= Part 10")->toc()[0]['html']);
    }

    public function testTocKeepsTheFootnoteNumbersBesideANoteThatThePageDoesNotWrite(): void
    {
        $part = static fn (array $request): array => ['id' => $request['path'] ?? 'part.crv', 'text' => "= Part {{ \$s }}\n\n[^e]: = Hidden"];
        $result = (new CarveConverter(['headingIds' => 'off', 'includes' => ['resolver' => $part]]))
            ->render("{\$s}: sn[^e]\n\nText[^b]\n\n{{ part.crv }}\n\n= Two[^a]\n\n[^a]: alpha\n\n[^b]: beta");
        $entries = array_column($result->toc(), 'html', 'text');
        self::assertStringContainsString('<sup>2</sup>', $entries['Two']);
        self::assertStringContainsString('<h1>' . $entries['Two'] . '</h1>', $result->html);
    }

    public function testAHeadingInANoteDoesNotShiftTheOthers(): void
    {
        foreach (['[^n]', ''] as $use) {
            $result = (new CarveConverter(['headingIds' => 'off']))
                ->render("[^n]: Note\n\n    = Inner\n\nText[^b]\n\n= One[^a]\n\nEnd{$use}\n\n[^a]: alpha\n\n[^b]: beta");
            $entries = array_column($result->toc(), 'html', 'text');
            self::assertStringContainsString('<sup>2</sup>', $entries['One']);
            self::assertStringContainsString('>' . $entries['One'] . '</h1>', $result->html);
        }
    }

    public function testAHeadingInAnExtensionIsNotMixedUpWithAnotherElement(): void
    {
        $converter = new CarveConverter(['headingIds' => 'off', 'extensions' => (new ExtensionFactory())->create('details')]);
        $toc = $converter->render("::: {role=heading}\nBox\n:::\n\n::: details \"More\"\n== In[^a]\n:::\n\n= Last[^b]\n\n[^a]: alpha\n\n[^b]: beta")->toc();
        self::assertNotEmpty($toc);
        foreach ($toc as $entry) {
            self::assertStringStartsWith($entry['text'] . '<a ', $entry['html']);
        }
    }

    /**
     * @param string $source
     * @param list<string> $texts
     */
    #[DataProvider('containerHeadings')]
    public function testTocListsAHeadingInAContainerOnce(string $source, array $texts): void
    {
        $factory = new ExtensionFactory();
        $extensions = [...$factory->create('details'), ...$factory->create('spoiler'), ...$factory->create('tabs')];
        $bare = [Details::bundle()->withoutRenderers(), Spoiler::bundle()->withoutRenderers(), Tabs::bundle()->withoutRenderers()];
        $source = "Text[^c]\n\n{$source}\n\n= After[^b]\n\n[^a]: alpha\n\n[^b]: beta\n\n[^c]: gamma";
        foreach (['keep-case', 'off'] as $ids) {
            foreach ([['extensions' => $extensions], ['extensions' => $extensions, 'mode' => 'static'], ['extensions' => $bare]] as $options) {
                $result = (new CarveConverter($options + ['headingIds' => $ids]))->render($source);
                self::assertSame([...$texts, 'After'], array_column($result->toc(), 'text'));
                self::assertSame($ids === 'off' ? array_fill(0, count($texts) + 1, '') : [...$texts, 'After'], array_column($result->toc(), 'id'));
                foreach ($result->toc() as $entry) {
                    self::assertStringContainsString('<sup>', $entry['html']);
                    self::assertSame(1, substr_count($result->html, '>' . $entry['html'] . '</h1>'));
                }
            }
        }
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function containerHeadings(): array
    {
        return [
            'details' => ["::: details \"More\"\n= Inside[^a]\n:::", ['Inside']],
            'spoiler' => ["::: spoiler \"More\"\n= Inside[^a]\n:::", ['Inside']],
            'tabs' => [":::: tabs\n::: tab \"A\"\n= One[^a]\n:::\n::: tab \"B\"\n= Two[^b]\n:::\n::::", ['One', 'Two']],
            'details in a tab' => ["::::: tabs\n:::: tab \"A\"\n::: details \"More\"\n= Deep[^a]\n:::\n::::\n:::::", ['Deep']],
        ];
    }

    public function testAHostRendererDoesNotMixUpTheHeadingsWithoutIds(): void
    {
        $toc = (new CarveConverter([
            'headingIds' => 'off',
            'extensions' => (new ExtensionFactory())->create('details'),
            'renderers' => ['carve.details' => static fn (): string => '<h1>Own</h1>'],
        ]))->render("::: details \"More\"\n= Inside\n:::\n\n= After")->toc();
        self::assertSame(['Inside', 'After'], array_column($toc, 'html'));
    }

    #[DataProvider('renderModes')]
    public function testAReplacedStandardRendererDoesNotMixUpTheHeadingsWithoutIds(string $mode): void
    {
        $own = static fn (Node $node, RenderHost $host): OutputNode => new Element('h1', [], [new Text('Own')]);
        $anonymous = new class implements NodeRenderer {
            public function render(Node $node, RenderHost $host): OutputNode
            {
                return new Element('h1', [], [new Text('Own')]);
            }
        };
        $wrapped = [(new ClosureRenderer($own))->render(...), new TrustedRawRenderer(new TrustedRawRenderer($own))];
        foreach ([$own, ...$wrapped, $anonymous, $anonymous->render(...)] as $renderer) {
            $definition = Details::bundle()->definitions()[0]->withRenderer($renderer)->withBuildTimeRenderer($renderer);
            $toc = (new CarveConverter(['headingIds' => 'off', 'mode' => $mode, 'extensions' => [$definition]]))
                ->render("::: details \"More\"\n= Inside\n:::\n\n= After")->toc();
            self::assertSame(['Inside', 'After'], array_column($toc, 'html'));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function renderModes(): array
    {
        return ['interactive' => ['interactive'], 'static' => ['static']];
    }

    public function testTocKeepsAHeadingThatOnlyTheFallbackHolds(): void
    {
        $details = Details::bundle()->definitions()[0];
        $definition = new ExtensionDefinition(
            'test.box',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'box'),
            transform: static function (Claim $claim): ?BlockExtension {
                $node = $claim->typedNode();

                return $node instanceof Div ? new BlockExtension([], 'test.box', $node->children, '1') : null;
            },
            renderer: static fn (Node $node, RenderHost $host): OutputNode => $host->blocks($node instanceof BlockExtension ? $node->fallback : []),
        );
        $source = "::: box\n= Inside\n\n::: details \"More\"\n= Deep\n:::\n:::\n\n= After";
        foreach (['keep-case', 'off'] as $ids) {
            $result = (new CarveConverter(['headingIds' => $ids, 'extensions' => [$definition, $details]]))->render($source);
            self::assertSame(3, substr_count($result->html, '<h1'));
            self::assertSame(['Inside', 'Deep', 'After'], array_column($result->toc(), 'text'));
        }
    }

    #[DataProvider('renderModes')]
    public function testTocKeepsAHeadingInAnExtensionWithoutARendererInsideAContainer(string $mode): void
    {
        $source = "= Same\n\n:::::: details \"More\"\n::::: tabs\n:::: tab \"A\"\n= Same[^a]\n\n= Same\n::::\n:::::\n::::::\n\n= After\n\n[^a]: alpha";
        $tabs = Tabs::bundle()->withoutRenderers();
        $own = static fn (Node $node, RenderHost $host): OutputNode => $host->blocks(
            $node instanceof BlockExtension ? array_values(array_filter($node->slots->items['body'] ?? [], static fn (Node $child): bool => $child instanceof BlockContent)) : [],
        );
        $replaced = Details::bundle()->definitions()[0]->withRenderer($own)->withBuildTimeRenderer($own);
        foreach ([Details::bundle(), $replaced] as $details) {
            $result = (new CarveConverter(['mode' => $mode, 'extensions' => [$details, $tabs]]))->render($source);
            self::assertSame(['Same', 'Same', 'Same', 'After'], array_column($result->toc(), 'text'));
            foreach ($result->toc() as $entry) {
                self::assertStringContainsString('id="' . $entry['id'] . '"', $result->html);
            }
            self::assertCount(4, array_unique(array_column($result->toc(), 'id')));
        }
    }

    public function testAnAuthoredHeadingWithTheClassOfALabelKeepsItsFootnoteNumber(): void
    {
        $source = "Text[^c]\n\n{.tabs-label}\n=== Inside[^a]\n\n:::: tabs\n::: tab \"A\"\n{.tabs-label}\n=== One[^b]\n:::\n::::\n\n[^a]: alpha\n\n[^b]: beta\n\n[^c]: gamma";
        $result = (new CarveConverter([
            'headingIds' => 'off',
            'mode' => 'static',
            'extensions' => (new ExtensionFactory())->create('tabs'),
        ]))->render($source);
        self::assertSame(['Inside', 'One'], array_column($result->toc(), 'text'));
        foreach ($result->toc() as $entry) {
            self::assertSame(1, substr_count($result->html, '>' . $entry['html'] . '</h3>'));
        }
    }

    public function testTocWithoutIdsDoesNotRenderAgain(): void
    {
        $renders = 0;
        $count = new ExtensionDefinition('test.count', '1', documentTransform: static function (Document $view) use (&$renders): Document {
            $renders++;

            return $view;
        });
        $converter = new CarveConverter(['headingIds' => 'off', 'extensions' => [$count]]);
        self::assertCount(3, $converter->render("= One\n\n= Two\n\n= Three")->toc());
        self::assertSame(1, $renders);
    }

    public function testMetadataDoesNotRenderThePageAgain(): void
    {
        $calls = 0;
        $extension = Name::Mermaid->create([]);
        $renderer = static function () use (&$calls): string {
            $calls++;

            return 'Diagram';
        };
        $converter = new CarveConverter([
            'extensions' => [$extension],
            'renderers' => [$extension->definitions()[0]->name => $renderer],
        ]);
        self::assertCount(1, $converter->render("= Title\n\n```mermaid\nA-->B\n```")->toc());
        self::assertSame(1, $calls);
    }

    public function testLintReadsARelativeSourceNameFromTheIncludeRoot(): void
    {
        $source = "{{ child.crv }}\n";
        $directory = $this->directory(['main.crv' => $source, 'child.crv' => "Fine.\n", 'docs/main.crv' => "Other.\n"]);
        $previous = (string)getcwd();
        chdir($directory . '/docs');
        try {
            self::assertSame([], (new CarveManager([]))->lint($source, $directory, 'main.crv'));
            self::assertCount(1, (new CarveManager([]))->lint("{{ main.crv }}\n", $directory, './main.crv'));
        } finally {
            chdir($previous);
        }
    }

    public function testTocKeepsALevelAboveSixInARoundtripRender(): void
    {
        $toc = (new CarveConverter(['roundtrip' => true, 'headingShift' => 1]))->render('====== Test')->toc();
        self::assertSame([['level' => 7, 'text' => 'Test', 'html' => 'Test', 'id' => 'Test']], $toc);
    }

    public function testACustomResolverIsAskedOnceAndLocatesItsOwnWarnings(): void
    {
        $calls = 0;
        $resolver = static function (array $request) use (&$calls): array {
            $calls++;

            return ['id' => 'part.crv', 'text' => "= A{$calls}\n\n`<i>`{=html}"];
        };
        $converter = new CarveConverter(['profile' => 'article', 'includes' => ['resolver' => $resolver]]);
        $result = $converter->render('{{ part.crv }}');
        self::assertSame(1, $calls);
        self::assertStringContainsString('A1', $result->html);
        self::assertSame('A1', $result->toc()[0]['text']);
        self::assertSame(['part.crv', 3, 1], [$result->warnings[0]['file'], $result->warnings[0]['line'], $result->warnings[0]['column']]);
        self::assertStringContainsString('A2', $converter->toHtml('{{ part.crv }}'));
    }

    public function testAnIndentedSlotKeepsItsStructure(): void
    {
        self::assertSame(
            Blade::render("<x-carve>\n- one\n- two\n</x-carve>"),
            Blade::render("<x-carve>\n    - one\n    - two\n</x-carve>"),
        );
        self::assertStringContainsString("<code>a\n  b", Blade::render("<x-carve>\n    ```\n    a\n      b\n    ```\n</x-carve>"));
        // Nested on purpose: the first line has no indentation of its own to remove.
        self::assertSame(2, substr_count(Blade::render("<x-carve>\n- one\n    - two\n</x-carve>"), '<ul>'));
        self::assertStringNotContainsString("\u{200B}", Blade::render('<x-carve /><x-carve>a</x-carve><x-carve source="b"> </x-carve>'));
    }

    public function testExtensionNameCasesAreAcceptedInTheConfiguration(): void
    {
        config()->set('carve.converters.default.extensions', [
            'details',
            Name::CodeCallouts,
            ['type' => Name::ExternalLinks, 'internal_hosts' => ['example.com']],
        ]);
        self::assertStringContainsString('<p>a</p>', app(CarveManager::class)->toHtml('a'));
    }

    public function testPositionsAreThoseOfTheEngine(): void
    {
        foreach (["A\r\n\r\n😀é [x][missing]\n", "\u{FEFF}é\nb\u{FEFF}c", "\n\n", ''] as $source) {
            $positions = new SourcePositions($source);
            $offsets = range(0, strlen($source));
            // In reading order, then backwards: the lookup continues from its last position.
            foreach ([...$offsets, ...array_reverse($offsets)] as $offset) {
                if ((ord($source[$offset] ?? '') & 0xC0) === 0x80) {
                    continue;
                }
                $expected = Engine::positionOf($source, $offset);
                self::assertSame(['line' => $expected->line, 'column' => $expected->column], $positions->at($offset));
            }
        }

        $directory = $this->directory(['doc.crv' => "A\r\n\r\n😀é [x][missing]"]);
        Artisan::call('carve:lint', ['paths' => [$directory . '/doc.crv']]);
        self::assertStringContainsString('doc.crv:3:4', Artisan::output());
    }

    public function testSuppressedWarningsAreCounted(): void
    {
        $result = (new CarveConverter(['profile' => 'comment']))->render(str_repeat("| a | b |\n\n", 101));
        self::assertCount(100, $result->warnings);
        self::assertSame(1, $result->suppressedWarnings);

        $directory = $this->directory(['main.crv' => str_repeat("| a | b |\n\n", 101)]);
        $report = (new CarveConverter(['profile' => 'comment']))->toHtmlFileWithReport($directory . '/main.crv');
        self::assertSame(1, $report['suppressedWarnings']);
    }

    public function testASelfIncludeIsRefusedAtTheFirstCycle(): void
    {
        $source = "= Top\n\n{{ main.crv }}\n";
        $directory = $this->directory(['main.crv' => $source]);
        $converter = new CarveConverter(includeRoot: $directory);
        $result = $converter->renderFile($directory . '/main.crv');
        self::assertSame(1, substr_count($result->html, '<h1>'));
        self::assertSame(['main.crv'], array_column($result->dependencies, 'path'));
        self::assertSame("# Top\n\n{{ main.crv }}\n", $converter->renderFileAs($directory . '/main.crv', 'markdown'));
        $findings = (new CarveManager(['default' => $converter]))->lint($source, $directory, $directory . '/main.crv');
        self::assertCount(1, $findings);
        self::assertCount(0, $findings[0]->includedBy ?? []);
    }

    public function testAMissingParentRelativeIncludeIsNamedFromTheRoot(): void
    {
        $directory = $this->directory(['docs/main.crv' => "{{ ../later.crv }}\n\n{{ ../../out.crv }}\n"]);
        $converter = new CarveConverter(cache: new Repository(new ArrayStore()), includeRoot: $directory);
        self::assertSame(
            [['path' => 'later.crv', 'resolved' => false], ['path' => CarveConverter::OUTSIDE_ROOT, 'resolved' => false]],
            $converter->renderFile($directory . '/docs/main.crv')->dependencies,
        );
        file_put_contents($directory . '/later.crv', "Arrived.\n");
        self::assertStringContainsString('Arrived.', $converter->toHtmlFile($directory . '/docs/main.crv'));
    }

    public function testTocDoesNotMixUpHeadingsThatARendererReorders(): void
    {
        $extension = new ExtensionDefinition(
            'test.reverse',
            '1',
            ['body'],
            matcher: new Matcher(BlockExtensionForm::Div, 'reverse'),
            transform: static function (Claim $claim): ?BlockExtension {
                $div = $claim->typedNode();
                $body = $div instanceof Div ? $div->children : [];
                $body = array_values(array_filter($body, static fn (object $child): bool => $child instanceof Node));

                return $div instanceof Div ? new BlockExtension([], 'test.reverse', [], '1', slots: new NodeSlots(['body' => $body])) : null;
            },
            renderer: static fn (Node $node, RenderHost $host): OutputNode => $host->blocks(array_reverse(array_values(array_filter(
                $node instanceof BlockExtension ? $node->slots->items['body'] ?? [] : [],
                static fn (Node $child): bool => $child instanceof BlockContent,
            )))),
        );
        foreach (["= A\n\n== B", "{#i}\n= A\n\n{#i}\n== AB\n\n{#i}\n== B"] as $source) {
            $toc = (new CarveConverter(['headingIds' => 'off', 'extensions' => [$extension]]))->render("::: reverse\n{$source}\n:::\n\n{#i}\n= After")->toc();
            self::assertSame(array_column($toc, 'text'), array_column($toc, 'html'));
            self::assertSame(['After'], array_slice(array_column($toc, 'text'), -1));
        }
        $source = "Text[^b]\n\n::: reverse\n{#i}\n= A[^a]\n:::\n\n{#i}\n= After\n\n[^a]: alpha\n\n[^b]: beta";
        $toc = (new CarveConverter(['extensions' => [$extension]]))->render($source)->toc();
        self::assertStringContainsString('<sup>2</sup>', $toc[0]['html'] ?? '');
        self::assertSame('After', $toc[1]['html'] ?? '');
        $source = "Text[^b]\n\n::: reverse\n{#i}\n= A[^a]\n\n{#i}\n= See </#Zed>\n:::\n\n= Zed\n\n[^a]: alpha\n\n[^b]: beta";
        $toc = (new CarveConverter(['extensions' => [$extension]]))->render($source)->toc();
        self::assertSame(['A', 'See Zed', 'Zed'], array_column($toc, 'text'));
        self::assertStringContainsString('<sup>2</sup>', $toc[0]['html'] ?? '');
        self::assertSame('See <a href="#Zed">Zed</a>', $toc[1]['html'] ?? '');
        // Without a place for each heading, the order on the page decides.
        $toc = (new CarveConverter(['extensions' => [$extension]]))->render("::: reverse\n{#i}\n= A x\n\n{#i}\n= A $`x`\n:::")->toc();
        self::assertCount(2, array_unique(array_column($toc, 'html')));
        $links = (new ExtensionFactory())->create('heading_permalinks');
        self::assertCount(2, (new CarveConverter(['extensions' => [$extension, ...$links]]))->render("::: reverse\n{#i}\n= A\n\n{#i}\n= B\n:::")->toc());
    }
}
