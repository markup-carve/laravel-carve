<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\LaravelCarve\Service\CarveConverter;
use MarkupCarve\LaravelCarve\Service\CarveManager;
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
