<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Markdown;
use PHPUnit\Framework\TestCase;

/**
 * CommonMark autolinks, <https://...>. They used to reach the browser as an
 * unknown tag, so the URL vanished from the rendered page.
 */
final class MarkdownAutolinkTest extends TestCase
{
    public function testHttpsAutolinkBecomesLink(): void
    {
        $html = Markdown::toHtml('Reported by Jane (<https://example.com/jane>).');
        self::assertStringContainsString(
            '(<a href="https://example.com/jane">https://example.com/jane</a>)',
            $html
        );
    }

    public function testOtherSchemesAreLeftAlone(): void
    {
        $html = Markdown::toHtml('See <javascript:alert(1)> here.');
        self::assertStringNotContainsString('href="javascript:', $html);
    }

    public function testAutolinkInsideInlineCodeStaysText(): void
    {
        $html = Markdown::toHtml('Write `<https://example.com>` in Markdown.');
        self::assertStringContainsString('<code>&lt;https://example.com&gt;</code>', $html);
        self::assertStringNotContainsString('<a href', $html);
    }

    public function testMarkdownLinkStillWorks(): void
    {
        $html = Markdown::toHtml('[Docs](https://example.com/docs)');
        self::assertStringContainsString('<a href="https://example.com/docs">Docs</a>', $html);
    }
}
