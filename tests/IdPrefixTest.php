<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use InvalidArgumentException;
use MarkupCarve\Carve\Carve as Engine;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Options;
use MarkupCarve\LaravelCarve\Facades\Carve;
use MarkupCarve\LaravelCarve\Service\CarveConverter;
use MarkupCarve\LaravelCarve\Service\CarveConverterInterface;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use MarkupCarve\LaravelCarve\Service\ExtensionFactory;
use PHPUnit\Framework\Attributes\DataProvider;

class IdPrefixTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "= Title[^a]\n\nText[^a], [link](#Title).\n\n= Title\n\n[^a]: Note\n";

    public function testAPageWithTwoTextsHasUniqueIdsAndWorkingLinks(): void
    {
        $page = Blade::render(
            '@carve($source, \'default\', \'a-\')@carve($source, idPrefix: \'b-\')@carveRaw($source, \'c-\')'
            . '<x-carve :source="$source" id-prefix="d-" /><x-carve id-prefix="e-">Text^[Note]</x-carve>',
            ['source' => self::SOURCE],
        );
        $ids = $this->captures('~\sid="([^"]*)"~', $page);
        self::assertContains('a-fn1', $ids);
        self::assertContains('b-fnref1', $ids);
        self::assertContains('c-Title-2', $ids);
        self::assertContains('d-Title', $ids);
        self::assertContains('e-fn1', $ids);
        self::assertSame(array_unique($ids), $ids);
        self::assertStringNotContainsString('id-prefix', $page);
        $links = $this->captures('~\shref="#([^"]*)"~', $page);
        self::assertNotEmpty($links);
        self::assertSame([], array_diff($links, $ids));
    }

    public function testThereIsNoDefaultPrefix(): void
    {
        $expected = Engine::render(self::SOURCE);
        self::assertSame($expected, Carve::toHtml(self::SOURCE));
        self::assertSame($expected, Carve::toHtml(self::SOURCE, null, ''));
    }

    public function testEveryHtmlMethodTakesAPrefix(): void
    {
        $expected = Engine::render(self::SOURCE, new Options(idPrefix: 'p-'));
        $path = (string)tempnam(sys_get_temp_dir(), 'carve-prefix-');
        file_put_contents($path, self::SOURCE);
        try {
            self::assertSame($expected, Carve::toHtml(self::SOURCE, idPrefix: 'p-'));
            self::assertSame($expected, Carve::render(self::SOURCE, idPrefix: 'p-')->html);
            self::assertSame($expected, Carve::toHtmlRaw(self::SOURCE, 'p-'));
            self::assertSame($expected, Carve::toHtmlFile($path, idPrefix: 'p-'));
            self::assertSame($expected, Carve::toHtmlFileWithReport($path, idPrefix: 'p-')['value']);
            self::assertSame($expected, Carve::renderFile($path, idPrefix: 'p-')->html);
            self::assertSame($expected, Str::carve(self::SOURCE, null, 'p-'));
            self::assertSame($expected, (string)Str::of(self::SOURCE)->carve(null, 'p-'));
        } finally {
            unlink($path);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('outlineOptions')]
    public function testTheOutlineUsesThePrefixOfThePage(array $options): void
    {
        $source = "= One /x/[^a]\n\n= Same\n\n= Same\n\n{#own}\n== See </#own>\n\n{id=\"\"}\n= Empty\n\n[^a]: Note\n";
        $converter = new CarveConverter(options: $options);
        $plain = $converter->render($source)->toc();
        $rendered = $converter->withIdPrefix('p-')->render($source);
        self::assertCount(5, $plain);
        self::assertSame(array_column($plain, 'text'), array_column($rendered->toc(), 'text'));
        self::assertSame(array_column($plain, 'level'), array_column($rendered->toc(), 'level'));
        $expected = array_map(static fn (string $id): string => 'p-' . $id, array_column($plain, 'id'));
        self::assertSame($expected, array_column($rendered->toc(), 'id'));
        foreach ($rendered->toc() as $heading) {
            self::assertStringContainsString(' id="' . $heading['id'] . '"', $rendered->html);
            self::assertStringContainsString($heading['html'], $rendered->html);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function outlineOptions(): iterable
    {
        yield 'sections' => [[]];
        yield 'no sections' => [['sections' => false]];
        yield 'permalinks' => [['extensions' => (new ExtensionFactory())->create('heading_permalinks')]];
    }

    public function testAHeadingWithoutAnIdStaysWithoutOne(): void
    {
        $rendered = (new CarveConverter(options: ['headingIds' => 'off']))->withIdPrefix('p-')->render("= One\n\n= Two\n");
        self::assertSame(['', ''], array_column($rendered->toc(), 'id'));
        self::assertSame(['One', 'Two'], array_column($rendered->toc(), 'html'));
    }

    public function testThePrefixIsPartOfTheCacheKey(): void
    {
        $converter = new CarveConverter(cache: new Repository(new ArrayStore()));
        $manager = new CarveManager(['default' => $converter]);
        $path = (string)tempnam(sys_get_temp_dir(), 'carve-prefix-');
        file_put_contents($path, self::SOURCE);
        try {
            foreach ([null, 'a-', 'b-'] as $prefix) {
                $first = $manager->render(self::SOURCE, null, $prefix);
                self::assertStringContainsString(' id="' . $prefix . 'fn1"', $first->html);
                self::assertSame($prefix . 'Title', $first->toc()[0]['id']);
                self::assertSame($first, $manager->render(self::SOURCE, null, $prefix));
                self::assertSame($first->html, $manager->renderFile($path, null, $prefix)->html);
            }
        } finally {
            unlink($path);
        }
    }

    public function testAConverterWithAPrefixLeavesTheOriginalUnchanged(): void
    {
        $converter = new CarveConverter();
        $prefixed = $converter->withIdPrefix('p-');
        self::assertSame(['idPrefix' => 'p-'], $prefixed->options());
        self::assertSame([], $converter->options());
        self::assertSame($converter, $converter->withIdPrefix(''));
        self::assertStringContainsString(' id="Title"', $prefixed->withIdPrefix('')->toHtml(self::SOURCE));
    }

    public function testAnInvalidPrefixIsRefused(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('idPrefix');
        Carve::toHtml(self::SOURCE, idPrefix: 'a b');
    }

    public function testARenderedSourceNeedsAProfileForAPrefix(): void
    {
        $data = ['source' => Carve::render(self::SOURCE, 'comment')];
        $html = Blade::render('<x-carve :source="$source" profile="comment" id-prefix="p-" />', $data);
        self::assertStringContainsString(' href="#p-Title"', $html);
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('An id prefix needs the profile to render with');
        Blade::render('<x-carve :source="$source" id-prefix="p-" />', $data);
    }

    public function testAConverterWithoutPrefixSupportRefusesAPrefix(): void
    {
        $custom = $this->createStub(CarveConverterInterface::class);
        $custom->method('toHtml')->willReturn('custom');
        $manager = new CarveManager(['custom' => $custom], 'custom');
        self::assertSame('custom', $manager->toHtml('x'));
        self::assertSame('custom', $manager->toHtml('x', null, ''));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Carve converter "custom" does not support an id prefix');
        $manager->toHtml('x', null, 'p-');
    }

    /**
     * @return list<string>
     */
    private function captures(string $pattern, string $html): array
    {
        preg_match_all($pattern, $html, $matches);

        return $matches[1];
    }
}
