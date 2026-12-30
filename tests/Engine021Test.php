<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\LaravelCarve\Service\CarveConverter;
use MarkupCarve\LaravelCarve\Service\CarveManager;
use MarkupCarve\LaravelCarve\Service\HostOptions;
use MarkupCarve\LaravelCarve\Tiptap\TiptapConverter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Engine021Test extends TestCase
{
    #[Test]
    public function testTheHostUsesTheTypedArrowContract(): void
    {
        $converter = new CarveConverter();
        $source = "a <=> b\n\n---> <--- <---> ===> <=== <===>\n";

        self::assertSame("<p>a &lt;=&gt; b</p>\n<p>⟶ ⟵ ⟷ ⟹ ⟸ ⟺</p>", $converter->toHtml($source));
        self::assertInstanceOf(Document::class, $converter->parse($source));
    }

    #[Test]
    public function testTheHostAcceptsATypedIncludeResolver(): void
    {
        $resolver = static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse('First', $request->path);
        $converter = new CarveConverter(['includes' => ['resolver' => $resolver]]);

        self::assertSame('<p>First</p>', $converter->toHtml('{{ page.crv }}'));
    }

    #[Test]
    public function testTheIncludeCountLimitReachesTheEngine(): void
    {
        $resolver = static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse('Text', $request->path);
        $source = "{{ a.crv }}\n\n{{ b.crv }}\n";
        $render = static fn (array $limits): string => (new CarveConverter(['includes' => ['resolver' => $resolver] + $limits]))->toHtml($source);

        self::assertSame(2, substr_count($render([]), '<p>Text</p>'));
        self::assertSame(1, substr_count($render(['count' => 1]), '<p>Text</p>'));
        $this->expectException(InvalidArgumentException::class);
        $render(['count' => '1']);
    }

    #[Test]
    public function testLegacyIncludeAdapterPreservesOptionsAndFailure(): void
    {
        $seen = null;
        $resolver = static function (array $request) use (&$seen): array {
            $seen = $request;

            return ['error' => 'size-exceeded', 'id' => 'page.crv'];
        };
        $options = (new HostOptions(['includes' => ['resolver' => $resolver]]))->render();
        $request = new IncludeRequest('page.crv', 100, new IncludeNodeOptions(lines: '2-3', code: true));
        self::assertNotNull($options->includes);
        $resolver = $options->includes->resolver;
        self::assertIsCallable($resolver);
        $answer = $resolver($request);

        self::assertIsArray($seen);
        self::assertSame(['lines' => '2-3', 'code' => true], $seen['options']);
        self::assertSame(IncludeFailure::SizeExceeded, $answer->failure);
        self::assertSame('page.crv', $answer->id);
    }

    #[Test]
    public function testTocHeadingKeepsDocumentReferenceDefinitions(): void
    {
        $result = (new CarveConverter())->render("# [Hi][ref]\n\n[ref]: https://example.com\n");

        self::assertSame('<a href="https://example.com">Hi</a>', $result->toc()[0]['html']);
    }

    #[Test]
    public function testDocumentedTiptapCallbacksRemainAccepted(): void
    {
        $manager = new CarveManager(['default' => new CarveConverter()]);
        $mapping = [

            'nodes' => [

                'custom' => [
                    'toTree' => static fn (): null => null,
                    'fromTree' => static fn (): null => null,
                    'carve' => true,
                    'ignoredAttributes' => ['editorOnly'],
                ],
            ],
        ];
        $converter = new TiptapConverter($manager, $mapping);

        self::assertSame("\n", $converter->toCarve(['type' => 'doc', 'content' => []]));
    }
}
