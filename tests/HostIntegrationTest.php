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
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve as Engine;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Extension\Tabs;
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
                    $entry('Two One', 'Two <!-- <a href="#a">Raw</a> -->&lt;/#a&gt;', ''),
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
        $tabs = ['extensions' => (new ExtensionFactory())->create('tabs')];
        $plainTabs = [

            'extensions' => array_map(
                static fn (ExtensionDefinition $definition): ExtensionDefinition => $definition->withoutRenderers(),
                array_values(Tabs::bundle()->definitions()),
            ),
        ];
        $tabbed = "Text[^b]\n\n:::: tabs\n::: tab \"A\"\n= One[^a]\n:::\n::: tab \"B\"\n= Two\n:::\n::::\n\n= After[^c]";

        return [
            'no ids' => ["Text[^b]\n\n= One[^a]\n\n> = Two^[own] and[^b]\n\n== Three[^c]" . $notes, $off, ['One', 'Two and', 'Three']],
            'no sections' => ["Text[^b]\n\n= One[^a]" . $notes, $off + ['sections' => false], ['One']],
            'some ids' => ["Text[^b]\n\n= One[^a]\n\n{#two}\n= Two[^c]" . $notes, $off, ['One', 'Two']],
            'included file' => ["= One[^a]\n\n{{ part.crv }}\n\n= Two[^b]" . $notes, $off + ['includes' => ['resolver' => $part]], ['One', 'Part', 'Two']],
            'missing include' => ["Text[^b]\n\n= One[^a]\n\n{{ missing.crv }}" . $notes, $off, ['One']],
            'title with a note' => ["::: note \"T[^b]\"\n= One[^a]\n:::" . $notes, $off, ['One']],
            'note in an extension' => ["::: details \"More\"\nText[^b]\n:::\n\n= One[^a]" . $notes, $off + $details, ['One']],
            'heading in details' => ["Text[^b]\n\n::: details \"More\"\n= Inside[^a]\n:::\n\n= After[^c]" . $notes, $off + $details, ['Inside', 'After']],
            'headings in tabs' => [$tabbed . $notes, $off + $tabs, ['One', 'Two', 'After']],
            'headings in static tabs' => [$tabbed . $notes, $off + $tabs + ['mode' => 'static'], ['One', 'Two', 'After']],
            'headings in tabs without a renderer' => [$tabbed . $notes, $off + $plainTabs, ['One', 'Two', 'After']],
            'tabs in details' => [
                "::::: details \"More\"\n= In[^b]\n\n{$tabbed}\n:::::\n\n= In[^a]" . $notes, $off + [
                    'extensions' => [...$details['extensions'], ...$tabs['extensions']],
                ], ['In', 'One', 'Two', 'After', 'In'],
            ],
            'heading like a tab title' => [":::: tabs\n::: tab \"A\"\n=== A[^b]\n:::\n::::\n\n= B[^a]" . $notes, $off + $tabs + ['mode' => 'static'], ['A', 'B']],
            'math and image in details' => ["Text[^b]\n\n::: details \"More\"\n= $`x`[^a]\n\n= ![alt](x.png) pic[^c]\n:::" . $notes, $off + $details, ['x', 'alt pic']],
            'shifted heading in details' => ["Text[^b]\n\n::: details \"More\"\n= Inside[^a]\n:::" . $notes, $off + $details + ['headingShift' => 1], ['Inside']],
            'shifted heading in tabs without a renderer' => [$tabbed . $notes, $off + $plainTabs + ['headingShift' => 1], ['One', 'Two', 'After']],
            'section numbers in details' => [
                "= One\n\n::: details \"More\"\n= Two[^a]\n:::\n\n= Three" . $notes, $off + [
                    'extensions' => [...$details['extensions'], ...(new ExtensionFactory())->create('heading_numbers')],
                ], ['One', 'Two', 'Three'],
            ],
            'section numbers' => ["> = Nested\n\n= Top[^a]" . $notes, $off + ['extensions' => (new ExtensionFactory())->create('heading_numbers')], ['Nested', 'Top']],
            'profile without headings' => ['= One' . $notes, $off + ['profile' => 'comment'], []],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param list<string> $texts
     */
    #[DataProvider('unnamedHeadings')]
    public function testTocListsEachHeadingWithAnIdOnce(string $source, array $options, array $texts): void
    {
        $result = (new CarveConverter(['headingIds' => 'keep-case'] + $options))->render($source);
        self::assertSame($texts, array_column($result->toc(), 'text'));
        $ids = array_column($result->toc(), 'id');
        self::assertSame(array_unique($ids), $ids);
        foreach ($result->toc() as $entry) {
            self::assertStringContainsString('>' . $entry['html'] . '</h' . $entry['level'] . '>', $result->html);
            self::assertSame(1, substr_count($result->html, ' id="' . $entry['id'] . '"'));
        }
    }

    public function testTocListsTheFallbackOfAnExtension(): void
    {
        $extension = new ExtensionDefinition(
            'test.box',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'box'),
            transform: static function (Claim $claim): ?BlockExtension {
                $div = $claim->typedNode();

                return $div instanceof Div ? new BlockExtension([], 'test.box', $div->children, '1') : null;
            },
            renderer: static fn (Node $node, RenderHost $host): OutputNode => $host->blocks($node instanceof BlockExtension ? $node->fallback : []),
        );
        foreach (['keep-case', 'off'] as $ids) {
            $result = (new CarveConverter(['headingIds' => $ids, 'extensions' => [$extension]]))->render("::: box\n= In\n:::\n\n= After");
            self::assertSame(['In', 'After'], array_column($result->toc(), 'text'));
        }
    }

    public function testTocListsAHeadingThatOnlyTheFallbackHolds(): void
    {
        $extension = new ExtensionDefinition(
            'test.box',
            '1',
            ['lead'],
            matcher: new Matcher(BlockExtensionForm::Div, 'box'),
            transform: static function (Claim $claim): ?BlockExtension {
                $div = $claim->typedNode();

                $lead = $div instanceof Div ? $div->children[0] ?? null : null;

                return $div instanceof Div && $lead instanceof Node
                    ? new BlockExtension([], 'test.box', $div->children, '1', slots: new NodeSlots(['lead' => [$lead]]))
                    : null;
            },
        );
        foreach (['keep-case', 'off'] as $ids) {
            $result = (new CarveConverter(['headingIds' => $ids, 'extensions' => [$extension]]))
                ->render("::: box\n= One\n\n= Two\n:::\n\n= After");
            self::assertSame(['One', 'Two', 'After'], array_column($result->toc(), 'text'));
        }
    }

    public function testTocListsAHeadingTheRendererWritesTwiceAsOftenAsThePage(): void
    {
        $body = static fn (Node $node): array => $node instanceof BlockExtension
            ? array_values(array_filter($node->slots->items['body'] ?? [], static fn (Node $child): bool => $child instanceof BlockContent))
            : [];
        $extension = new ExtensionDefinition(
            'test.twice',
            '1',
            ['body'],
            matcher: new Matcher(BlockExtensionForm::Div, 'twice'),
            transform: static function (Claim $claim): ?BlockExtension {
                $div = $claim->typedNode();

                if (!$div instanceof Div) {
                    return null;
                }
                $body = array_values(array_filter($div->children, static fn (object $child): bool => $child instanceof Node));

                return new BlockExtension([], 'test.twice', $div->children, '1', slots: new NodeSlots(['body' => $body]));
            },
            renderer: static fn (Node $node, RenderHost $host): OutputNode => $host->blocks([...$body($node), ...$body($node)]),
        );
        $sources = ["{#x}\n= A[^a]\n\n= B", "= A[^a]\n\n= B", "{#x}\n= A[^a]\n\n{#x}\n= B"];
        foreach ($sources as $source) {
            $class = (new ExtensionFactory())->create(['type' => 'default_attributes', 'defaults' => ['heading' => ['class' => 'd']]]);
            foreach ([[], ['headingIds' => 'off'], ['rawHtml' => true], ['headingIds' => 'off', 'extensions' => [$extension, ...$class]]] as $options) {
                $result = (new CarveConverter($options + ['extensions' => [$extension]]))
                    ->render("Text[^b]\n\n::: twice\n{$source}\n:::\n\n[^a]: alpha\n\n[^b]: beta");
                self::assertSame(['A', 'B', 'A', 'B'], array_column($result->toc(), 'text'));
                self::assertSame(2, substr_count(implode('', array_column($result->toc(), 'html')), '<sup>2</sup>'));
                $raw = "\n\n```=html\n<!-- <h2> --><h2 class='x'>Raw</h2>\n```";
                $result = (new CarveConverter(['rawHtml' => true] + $options + ['extensions' => [$extension]]))
                    ->render("::: twice\n{$source}\n:::{$raw}");
                self::assertSame(['A', 'B', 'A', 'B'], array_column($result->toc(), 'text'));
            }
        }
    }

    public function testTocTakesTheHtmlOfAHeadingAndNotOfATitleWithItsText(): void
    {
        $factory = new ExtensionFactory();
        $spoiler = ['extensions' => (new ExtensionFactory())->create('spoiler'), 'mode' => 'static'];
        $cases = [
            ["::: spoiler \"Logo\"\n=== ![Logo](x.png)\n:::", $spoiler],
            ["```=html\n<h1>Logo</h1>\n```\n\n= ![Logo](x.png)", ['rawHtml' => true]],
        ];
        foreach ($cases as [$source, $options]) {
            $toc = (new CarveConverter($options + ['headingIds' => 'off']))->render($source)->toc();
            self::assertSame(['<img src="x.png" alt="Logo">'], array_column($toc, 'html'));
        }
        $class = (new ExtensionFactory())->create(['type' => 'default_attributes', 'defaults' => ['heading' => ['class' => 'd']]]);
        $cases = [
            ["::: spoiler \"A\"\nx\n:::\n\n=== [A][nope]", $spoiler, '[A][nope]'],
            ["```=html\n<h1>A</h1>\n```\n\n= *A*", ['rawHtml' => true, 'extensions' => $class], '<strong>A</strong>'],
        ];
        $cases[] = ["`<h1>`{=html}Intro`</h1>`{=html}\n\n= [Intro](/u)", ['rawHtml' => true, 'extensions' => $class], '<a href="/u">Intro</a>'];
        $cases[] = [
            ":::: tabs\n::: tab \"A\"\nx\n:::\n::::\n\n{.tabs-label}\n=== *A*",
            ['mode' => 'static', 'extensions' => [...(new ExtensionFactory())->create('tabs'), ...$class]],
            '<strong>A</strong>',
        ];
        $title = $factory->create(['type' => 'default_attributes', 'defaults' => ['heading' => ['class' => 'tabs-label']]]);
        $cases[] = [
            "::: code-group\n```php [A]\nx\n```\n:::\n\n=== *A*",
            ['mode' => 'static', 'extensions' => [...$factory->create(['type' => 'code_group', 'label_class' => 'x']), ...$title]],
            '<strong>A</strong>',
        ];
        $label = $factory->create(['type' => 'code_group', 'label_class' => 'x']);
        $id = $factory->create(['type' => 'default_attributes', 'defaults' => ['heading' => ['id' => 'zz']]]);
        $cases[] = [
            "::: code-group\n```php [A]\nx\n```\n:::\n\n=== A[^a]\n\n[^a]: note",
            ['mode' => 'static', 'extensions' => [...$label, ...$title]],
            'A<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a>',
        ];
        $cases[] = [
            "::: code-group\n```php [A]\nx\n```\n:::\n\n=== A",
            ['mode' => 'static', 'extensions' => [...$label, ...$factory->create('heading_numbers'), ...$title]],
            '<span class="section-number">1</span> A',
        ];
        $cases[] = [
            "::: code-group\n```php [A]\nx\n```\n\n```js [B]\ny\n```\n:::\n\n=== *A*",
            ['mode' => 'static', 'extensions' => [...$label, ...$id]],
            '<strong>A</strong>',
        ];
        foreach ($cases as [$source, $options, $html]) {
            $toc = (new CarveConverter($options + ['headingIds' => 'off']))->render($source)->toc();
            self::assertSame([$html], array_column($toc, 'html'));
        }
    }

    public function testTocKeepsHeadingsWithTheSameTextApart(): void
    {
        $toc = (new CarveConverter(['headingIds' => 'off', 'rawHtml' => true]))
            ->render("= Intro\n\n= *Intro*\n\n```=html\n<h1>Intro</h1>\n```")->toc();
        self::assertSame(['Intro', '<strong>Intro</strong>'], array_column($toc, 'html'));
        $toc = (new CarveConverter(['extensions' => (new ExtensionFactory())->create('details')]))
            ->render("::: details\n{#i}\n= A\n\n{#i}\n= {+A+}\n:::")->toc();
        self::assertSame(['A', '<ins>A</ins>'], array_column($toc, 'html'));
    }

    public function testTocListsAHeadingWithAnInlineExtensionOnce(): void
    {
        $factory = new ExtensionFactory();
        $extensions = [...$factory->create('details'), ...$factory->create('color_swatch')];
        $toc = (new CarveConverter(['headingIds' => 'off', 'extensions' => $extensions]))
            ->render("::: details\n= A :color[#fff]\n:::")->toc();
        self::assertCount(1, $toc);
    }

    public function testTocListsAHeadingWithAnEmptyIdInAnExtension(): void
    {
        $toc = (new CarveConverter(['extensions' => (new ExtensionFactory())->create('details')]))->render("::: details \"More\"\n{id=\"\"}\n= A\n\n= B\n:::")->toc();
        self::assertSame([['A', ''], ['B', 'B']], array_map(static fn (array $entry): array => [$entry['text'], $entry['id']], $toc));
    }

    public function testTocDoesNotNumberAHeadingThatThePageDoesNotNumber(): void
    {
        $source = "T[^b]\n\n= A\n\n> == Quoted\n\n::: details \"More\"\n== B[^a]\n:::\n\n[^a]: x\n\n[^b]: y";
        $factory = new ExtensionFactory();
        $extensions = [...$factory->create('details'), ...$factory->create('heading_numbers')];
        foreach (['static', 'interactive'] as $mode) {
            $result = (new CarveConverter(['headingIds' => 'off', 'mode' => $mode, 'extensions' => $extensions]))->render($source);
            $html = array_column($result->toc(), 'html');
            self::assertSame(['<span class="section-number">1</span> A', 'Quoted', 'B<a id="fnref2" href="#fn2" role="doc-noteref"><sup>2</sup></a>'], $html);
            self::assertStringContainsString('<h2>' . $html[2] . '</h2>', $result->html);
        }
    }

    public function testTocTakesTheFallbackOfAHeadingWhenThePageShowsIt(): void
    {
        $factory = new ExtensionFactory();
        $extensions = [];
        foreach ([...$factory->create('details'), ...$factory->create('color_swatch')] as $bundle) {
            foreach ($bundle instanceof Bundle ? $bundle->definitions() : [$bundle] as $definition) {
                self::assertInstanceOf(ExtensionDefinition::class, $definition);
                $extensions[] = $definition->withoutRenderers();
            }
        }
        $result = (new CarveConverter(['headingIds' => 'off', 'mode' => 'static', 'extensions' => $extensions]))->render("::: details\n= A :color[#fff]\n:::");
        self::assertCount(1, $result->toc());
        self::assertStringContainsString('<h1>' . $result->toc()[0]['html'] . '</h1>', $result->html);
    }

    public function testTocDoesNotCountARawHeadingAsACopy(): void
    {
        $extensions = array_map(
            static fn (ExtensionDefinition $definition): ExtensionDefinition => $definition->withoutRenderers(),
            array_values(Details::bundle()->definitions()),
        );
        $source = "```=html\n<h1 id=\"A\">A</h1>\n```\n\n::: details\n= A\n:::";
        $pieces = "`<h1 id=\"A\">`{=html}A`</h1>`{=html}\n\n::: details\n= A\n:::";
        foreach ([$extensions, (new ExtensionFactory())->create('details')] as $list) {
            foreach (['keep-case', 'off'] as $ids) {
                $converter = new CarveConverter(['headingIds' => $ids, 'rawHtml' => true, 'extensions' => $list]);
                self::assertCount(1, $converter->render($source)->toc());
                self::assertCount(1, $converter->render($pieces)->toc());
            }
        }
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
        foreach (["= A\n\n== B", "{#i}\n= A\n\n{#i}\n== B"] as $source) {
            $toc = (new CarveConverter(['headingIds' => 'off', 'extensions' => [$extension]]))->render("::: reverse\n{$source}\n:::")->toc();
            self::assertSame(['A' => 'A', 'B' => 'B'], array_column($toc, 'html', 'text'));
        }
    }

    public function testTocKeepsTheOrderOfHeadingsWithAndWithoutAnOwnId(): void
    {
        $extensions = array_map(
            static fn (ExtensionDefinition $definition): ExtensionDefinition => $definition->withoutRenderers(),
            array_values(Details::bundle()->definitions()),
        );
        $result = (new CarveConverter(['extensions' => $extensions]))->render("::: details\n= A\n\n{#i}\n= B\n\n= C\n:::");
        self::assertSame(['A', 'i', 'C'], array_column($result->toc(), 'id'));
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
            foreach (range(0, strlen($source)) as $offset) {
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
}
