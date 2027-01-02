<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Tests\Service;

use MarkupCarve\Carve\Option\SocialRequest;
use MarkupCarve\Carve\Option\SocialResolver;

final class DailyUrls implements SocialResolver
{
    public static string $day = '';

    public function resolve(SocialRequest $request): string
    {
        return '/' . self::$day . '/' . $request->name;
    }
}
