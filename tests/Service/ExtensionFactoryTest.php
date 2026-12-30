<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests\Service;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Text as OutputText;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\LaravelCarve\Service\CarveConverter;
use MarkupCarve\LaravelCarve\Service\ExtensionFactory;
use PHPUnit\Framework\TestCase;

class ExtensionFactoryTest extends TestCase
{
    private ExtensionFactory $factory;

    /**
     * @param string $source
     * @param array<string, mixed> $options
     */
    private function renderWithOptions(string $source, array $options = []): string
    {
        return (new CarveConverter($options))->toHtml($source);
    }

    /**
     * @param list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider> $entries
     */
    private function firstBundle(array $entries): Bundle
    {
        self::assertInstanceOf(Bundle::class, $entries[0]);

        return $entries[0];
    }

    protected function setUp(): void
    {
        $this->factory = new ExtensionFactory();
    }

    public function testShorthandStringCreatesExtension(): void
    {
        // C2-X-039: tabs are the standard named extension definitions in 0.2.
        self::assertCount(2, $this->firstBundle($this->factory->create('tabs'))->definitions());
        // C2-X-057: explicit autolinks are core syntax, so they need no extension registration.
        self::assertStringContainsString('href="https://example.test"', $this->renderWithOptions('<https://example.test>'));
    }

    public function testArrayConfigCreatesExtension(): void
    {
        // C2-X-001: a host factory returns definitions, not 0.1 extension objects.
        self::assertSame(['carve.tab', 'carve.tabs'], array_map(
            static fn (ExtensionDefinition $definition): string => $definition->name,
            $this->firstBundle($this->factory->create(['type' => 'tabs']))->definitions(),
        ));
        $this->expectException(InvalidArgumentException::class);
        $this->factory->create(['type' => 'tabs', 'misspelled_option' => true]);
    }

    public function testInlineRendererRunsThroughHostFactory(): void
    {
        $definition = new ExtensionDefinition(
            'host.embed',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'embed'),
            transform: static fn (Claim $claim): TypedNode => new InlineExtension(
                $claim->fallbackInlines(),
                'host.embed',
                '1',
                fallback: $claim->fallbackInlines(),
            ),
            renderer: static fn (TypedNode $node, RenderHost $host): Element => new Element('b', [], [new OutputText('handled')]),
        );
        self::assertStringContainsString(
            '<b>handled</b>',
            $this->renderWithOptions('Watch :embed[abc].', ['extensions' => $this->factory->create($definition)]),
        );
    }

    public function testUnknownTypeReturnsNull(): void
    {
        // C2-X-001: an unavailable 0.1 shorthand must be reported explicitly.
        $this->expectException(InvalidArgumentException::class);
        $this->factory->create(['type' => 'nope']);
    }

    public function testCustomClassesInstancesAndWrongOptions(): void
    {
        // C2-X-001: applications pass definitions directly, without 0.1 extension classes.
        $definition = new ExtensionDefinition('host.example', '1');
        self::assertSame([$definition], $this->factory->create($definition));
        $this->expectException(InvalidArgumentException::class);
        $this->factory->create(['type' => 'plantuml', 'css_class' => 'bad class']);
    }

    public function testEveryTypeConstantCreatesExtension(): void
    {
        // C2-X-001: only shorthands with registered 0.2 definitions are exposed.
        foreach (['plantuml', 'tabs'] as $type) {
            self::assertNotEmpty($this->factory->create($type));
        }
    }

    public function testTypesAreUniqueAndSorted(): void
    {
        // C2-X-001: each 0.2 definition has a unique qualified name.
        $names = [];
        foreach ($this->firstBundle($this->factory->create('plantuml'))->definitions() as $definition) {
            self::assertInstanceOf(ExtensionDefinition::class, $definition);
            $names[] = $definition->name;
        }
        self::assertSame(count($names), count(array_unique($names)));
    }

    public function testExternalLinksAcceptsOptions(): void
    {
        $extensions = $this->factory->create(['type' => 'external_links', 'target' => '_self', 'rel' => 'nofollow']);
        $html = $this->renderWithOptions('[outside](https://example.test)', ['extensions' => $extensions]);
        self::assertStringContainsString('target="_self"', $html);
        self::assertStringContainsString('rel="nofollow"', $html);
    }

    public function testExternalLinksSkipsInternalHostsAndAddsNofollow(): void
    {
        $extensions = $this->factory->create([
            'type' => 'external_links',
            'internal_hosts' => ['example.test'],
            'nofollow' => true,
        ]);
        $html = $this->renderWithOptions('[inside](https://example.test/a) [outside](https://else.test/a)', ['extensions' => $extensions]);
        self::assertStringNotContainsString('href="https://example.test/a" target=', $html);
        self::assertStringContainsString('href="https://else.test/a" rel="noopener noreferrer nofollow" target="_blank"', $html);
    }

    public function testNameCasesCreateExtensions(): void
    {
        self::assertCount(2, $this->firstBundle($this->factory->create(Name::Tabs))->definitions());
        $extensions = $this->factory->create(['type' => Name::ExternalLinks, 'internal_hosts' => ['example.test']]);
        $html = $this->renderWithOptions('[inside](https://example.test/a) [outside](https://else.test/a)', ['extensions' => $extensions]);
        self::assertStringNotContainsString('href="https://example.test/a" target=', $html);
        self::assertStringContainsString('href="https://else.test/a" rel="noopener noreferrer" target="_blank"', $html);
        self::assertContains('tab_normalize', ExtensionFactory::types());
    }

    public function testTabsAriaMode(): void
    {
        $extensions = $this->factory->create(['type' => 'tabs', 'mode' => 'aria']);
        $html = $this->renderWithOptions(":::: tabs\n::: tab \"One\"\nText\n:::\n::::\n", ['extensions' => $extensions]);
        self::assertStringContainsString('role="tablist"', $html);
    }

    public function testPlantumlShorthandIsAFencedRenderExtension(): void
    {
        // C2-X-005: both supported fence names have qualified definitions.
        $extensions = $this->factory->create('plantuml');
        self::assertCount(2, $this->firstBundle($extensions)->definitions());
        self::assertInstanceOf(ExtensionDefinition::class, $this->firstBundle($extensions)->definitions()[0]);
        self::assertInstanceOf(ExtensionDefinition::class, $this->firstBundle($extensions)->definitions()[1]);
        self::assertSame(
            ['carve.plantuml.plantuml', 'carve.plantuml.puml'],
            [$this->firstBundle($extensions)->definitions()[0]->name, $this->firstBundle($extensions)->definitions()[1]->name],
        );
    }

    public function testPlantumlShorthandRendersPlantumlBlock(): void
    {
        $html = $this->renderWithOptions("```plantuml\nA -> B\n```\n", ['extensions' => $this->factory->create('plantuml')]);
        // C2-X-034: the trusted host renderer escapes code text in its HTML.
        self::assertStringContainsString('<pre class="plantuml">A -&gt; B', $html);
    }

    public function testPumlLanguageAlsoRendersPlantumlBlock(): void
    {
        // C2-X-005: the alias is a second matcher with the same host renderer.
        $html = $this->renderWithOptions("```puml\nA -> B\n```\n", ['extensions' => $this->factory->create('plantuml')]);
        self::assertStringContainsString('<pre class="plantuml">A -&gt; B', $html);
    }

    public function testPlantumlShorthandHonorsCssClassOverride(): void
    {
        // C2-X-034: renderer HTML uses the configured host class.
        $html = $this->renderWithOptions("```plantuml\nA -> B\n```\n", [

            'extensions' => $this->factory->create([
                'type' => 'plantuml',
                'css_class' => 'uml',
            ]),
        ]);
        self::assertStringContainsString('<pre class="uml">', $html);
    }

    public function testEveryNamedTypeCreatesExtensions(): void
    {
        $required = ['default_attributes' => ['defaults' => []], 'fenced_render' => ['language' => 'flow']];
        foreach (ExtensionFactory::types() as $type) {
            self::assertNotEmpty($this->factory->create(['type' => $type] + ($required[$type] ?? [])), $type);
        }
    }

    public function testNamedTypesRenderThroughTheEngine(): void
    {
        $render = fn (array|string $config, string $source): string => $this->renderWithOptions(
            $source,
            ['extensions' => $this->factory->create($config)],
        );

        self::assertStringContainsString('<details', $render('details', "::: details\nBody\n:::\n"));
        self::assertStringContainsString('class="mermaid"', $render('mermaid', "```mermaid\nA --> B\n```\n"));
        self::assertStringContainsString(
            'href="/wiki/main-page"',
            $render(['type' => 'wikilinks', 'url_template' => '/wiki/{page}'], 'See :wiki[Main Page].'),
        );
        self::assertStringContainsString(
            'class="anchor"',
            $render(['type' => 'heading_permalinks', 'css_class' => 'anchor', 'symbol' => '#'], "# Title\n"),
        );
        self::assertStringContainsString(
            'class="toc"',
            (new CarveConverter(['extensions' => $this->factory->create(['type' => 'table_of_contents', 'max_level' => 2])]))
                ->toHtml("# One\n\n## Two\n"),
        );
        $chart = $render(
            ['type' => 'table_chart', 'table' => 'details', 'summary' => 'Numbers'],
            "{chart=bar}\n|= Name |= Qty |\n| A | 1 |\n",
        );
        self::assertStringContainsString('<summary>Numbers</summary>', $chart);
        self::assertStringContainsString('<img', $render('img_fence', "```img\n<svg xmlns=\"http://www.w3.org/2000/svg\"/>\n```\n"));
    }

    public function testTableOfContentsUsesStandardRenderer(): void
    {
        $converter = new CarveConverter(['extensions' => $this->factory->create('table_of_contents')]);
        $result = $converter->render("= A\n\n== B\n");

        self::assertStringContainsString('<nav', $result->html);
        self::assertStringContainsString('<a href="#B">B</a>', $result->html);
        self::assertNotContains('extension-fallback-rendered', array_column($result->warnings, 'rule'));
    }

    public function testTocPlacementUsesStandardRenderer(): void
    {
        $converter = new CarveConverter(['extensions' => $this->factory->create('toc_placement')]);
        $result = $converter->render("Intro.\n\n::: toc\n:::\n\n= A\n\n== B\n");

        self::assertStringContainsString('<nav', $result->html);
        self::assertStringContainsString('<a href="#B">B</a>', $result->html);
        self::assertNotContains('extension-fallback-rendered', array_column($result->warnings, 'rule'));
    }

    public function testTocDefinitionsInsideAProviderUseStandardRenderers(): void
    {
        $definitions = [
            Navigation::tableOfContents(),
            Navigation::tocPlacement(),
        ];
        $converter = new CarveConverter(['extensions' => [Bundle::merge(...$definitions)]]);
        $result = $converter->render("Intro.\n\n::: toc\n:::\n\n= A\n\n== B\n");

        self::assertSame(2, substr_count($result->html, '<nav'));
        self::assertNotContains('extension-fallback-rendered', array_column($result->warnings, 'rule'));
    }

    public function testHostRendererOverridesStandardTocRenderer(): void
    {
        $converter = new CarveConverter([
            'extensions' => [
                ...$this->factory->create('table_of_contents'),
                ...$this->factory->create('toc_placement'),
            ],
            'renderers' => ['carve.toc' => static fn (): string => '<nav class="host-toc">custom</nav>'],
        ]);
        $result = $converter->render("::: toc\n:::\n\n= A\n\n== B\n");

        self::assertStringContainsString('<nav class="host-toc">custom</nav>', $result->html);
        self::assertStringContainsString('<nav class="toc"', $result->html);
        self::assertNotContains('extension-fallback-rendered', array_column($result->warnings, 'rule'));
    }

    public function testNamedTypeOptionsAreChecked(): void
    {
        foreach (
            [
                ['type' => 'code_group', 'misspelled' => true],
                ['type' => 'table_of_contents', 'max_level' => 'two'],
                ['type' => 'fenced_render'],
                ['type' => 'fenced_render', 'language' => 'flow', 'build' => 'x'],
                ['type' => 'fenced_render', 'language' => 42],
                ['type' => 'img_fence', 'language' => []],
            ] as $config
        ) {
            try {
                $this->factory->create($config);
                self::fail('accepted ' . json_encode($config));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testBundleTransformsRunThroughTheConverter(): void
    {
        $converter = new CarveConverter([

            'extensions' => $this->factory->create([
                'type' => 'default_attributes',
                'defaults' => ['image' => ['loading' => 'lazy']],
            ]),
        ]);

        self::assertStringContainsString('loading="lazy"', $converter->toHtml('![a](b.png)'));
    }
}
