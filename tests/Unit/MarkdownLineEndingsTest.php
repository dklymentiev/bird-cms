<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Markdown;
use PHPUnit\Framework\TestCase;

/**
 * Line endings must not change what the renderer produces. A file saved on
 * Windows arrives with CRLF; the trailing \r then defeated the anchored table
 * row match and a whole table came out as a paragraph of pipes.
 */
final class MarkdownLineEndingsTest extends TestCase
{
    private const TABLE = "| | Minimum |\n|---|---|\n| CPU | 4 cores |\n| RAM | 8 GB |\n";

    public function testCrlfTableRendersAsTable(): void
    {
        $html = Markdown::toHtml(str_replace("\n", "\r\n", self::TABLE));
        self::assertStringContainsString('<table', $html);
        self::assertStringNotContainsString('|---|', $html);
    }

    public function testOldMacCrTableRendersAsTable(): void
    {
        $html = Markdown::toHtml(str_replace("\n", "\r", self::TABLE));
        self::assertStringContainsString('<table', $html);
    }

    public function testCrlfAndLfGiveTheSameHtml(): void
    {
        $doc = "## Heading\n\nSome *text*.\n\n- one\n- two\n\n" . self::TABLE;
        self::assertSame(
            Markdown::toHtml($doc),
            Markdown::toHtml(str_replace("\n", "\r\n", $doc))
        );
    }

    public function testNoCarriageReturnSurvivesInOutput(): void
    {
        $html = Markdown::toHtml("Line one\r\nLine two\r\n");
        self::assertStringNotContainsString("\r", $html);
    }
}
