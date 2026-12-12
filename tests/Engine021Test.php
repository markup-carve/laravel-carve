<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\LaravelCarve\Service\CarveConverter;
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
}
