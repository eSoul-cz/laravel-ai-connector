<?php

declare(strict_types=1);

namespace Tests\Unit\Catalogue;

use App\Domain\Catalogue\TextCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextCleanerTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function markup(): array
    {
        return [
            'allowed tags stay without attributes' => ['<p class="x" onclick="y()">A <strong style="color:red">b</strong></p>', '<p>A <strong>b</strong></p>'],
            'a script goes with its content' => ['<p>A</p><script>alert(1)</script>', '<p>A</p>'],
            'an unknown tag goes, its text stays' => ['<div>A</div><img src="x" onerror="y()">', 'A'],
            'a javascript link loses its href' => ['<a href="javascript:alert(1)">x</a>', '<a>x</a>'],
            'a https link keeps its href' => ['<a href="https://example.com/?a=1&b=2" target="_blank" rel="x">x</a>', '<a href="https://example.com/?a=1&amp;b=2">x</a>'],
            'a relative link and a mail link stay' => ['<a href="/kolo">x</a><a href=\'mailto:a@b.cz\'>y</a>', '<a href="/kolo">x</a><a href="mailto:a@b.cz">y</a>'],
            'a protocol relative link goes' => ['<a href="//evil.example/x">x</a>', '<a>x</a>'],
            'an entity encoded javascript link goes' => ['<a href="&#106;avascript:alert(1)">x</a>', '<a>x</a>'],
            'another attribute that ends in href is not the href' => ['<a data-href="/jiny" href="/spravny">x</a>', '<a href="/spravny">x</a>'],
            'an href inside the value of another attribute is not the href' => ['<a title="x href=\'/jiny\'" href="/spravny">x</a>', '<a href="/spravny">x</a>'],
            'only a data-href gives no link' => ['<a data-href="/jiny">x</a>', '<a>x</a>'],
            'a list stays' => ['<ul><li>A</li><li>B</li></ul>', '<ul><li>A</li><li>B</li></ul>'],
        ];
    }

    public function test_a_plain_text_has_no_markup_and_no_script(): void
    {
        self::assertSame('Kolo Pro', TextCleaner::plain("  <b>Kolo</b> <script>alert(1)</script>Pro \r\n"));
        self::assertSame("Řádek\nDruhý", TextCleaner::plain("Řádek\r\nDruhý"));
    }

    public function test_a_rich_text_without_tags_becomes_paragraphs_with_escaped_characters(): void
    {
        self::assertSame('<p>Jedna &amp; dva</p><p>Tři<br>čtyři</p>', TextCleaner::richText("Jedna & dva\n\n\nTři\nčtyři"));
        self::assertSame('', TextCleaner::richText("  \n "));
    }

    #[DataProvider('markup')]
    public function test_a_rich_text_keeps_a_short_list_of_tags_and_a_safe_href(string $input, string $expected): void
    {
        self::assertSame($expected, TextCleaner::richText($input));
    }
}
