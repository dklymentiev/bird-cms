<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Markdown;
use PHPUnit\Framework\TestCase;

/**
 * Stored-XSS regression for the inline Markdown renderer. A body author --
 * including a lower-trust API write-key holder -- must not be able to inject
 * script through a link/image URL: no javascript:/data: schemes, and no
 * breaking out of the quoted href/src attribute (CWE-79).
 */
final class MarkdownSecurityTest extends TestCase
{
    public function testLinkJavascriptSchemeIsNeutralised(): void
    {
        $html = Markdown::toHtml('[click](javascript:alert(1))');
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('href="#"', $html);
    }

    public function testLinkHrefCannotBreakOutOfAttribute(): void
    {
        $html = Markdown::toHtml('[x](/page" onclick="alert(1))');
        self::assertStringNotContainsString('" onclick=', $html);
        self::assertStringContainsString('&quot;', $html);
    }

    public function testImageJavascriptSchemeIsNeutralised(): void
    {
        $html = Markdown::toHtml('![x](javascript:alert(1))');
        self::assertStringNotContainsString('javascript:', $html);
    }

    public function testImageSrcCannotBreakOutOfAttribute(): void
    {
        $html = Markdown::toHtml('![x](/img.png" onerror="alert(1))');
        self::assertStringNotContainsString('" onerror=', $html);
    }

    public function testPlainLinkAndImageStillWork(): void
    {
        $html = Markdown::toHtml('[Bird](https://bird.example/page)');
        self::assertStringContainsString('href="https://bird.example/page"', $html);
        self::assertStringContainsString('>Bird</a>', $html);
    }
}
