<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Library\SearchText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[CoversClass(SearchText::class)]
final class SearchTextTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function plain(): iterable
    {
        yield 'case' => ['BIG Shiny Tunes', 'big shiny tunes'];
        yield 'punctuation is one space' => ['AC/DC', 'ac dc'];
        yield 'runs of it too' => ['  Guns N\' Roses -- Live!! ', 'guns n roses live'];
        yield 'digits stay' => ['Blink-182', 'blink 182'];
        yield 'LIKE wildcards are not letters' => ['100% _pure_', '100 pure'];
        yield 'nothing' => ['   ', ''];
        yield 'only punctuation' => ['?!', ''];
    }

    #[DataProvider('plain')]
    public function test_a_name_is_lower_case_words(string $name, string $expected): void
    {
        $this->assertSame($expected, SearchText::normalise($name));
    }

    /** @return iterable<string, array{string, string}> */
    public static function accented(): iterable
    {
        yield 'acute' => ['Beyoncé', 'beyonce'];
        yield 'umlauts' => ['Mötley Crüe', 'motley crue'];
        yield 'ligature and eszett' => ['Æon Straße', 'aeon strasse'];
        yield 'Icelandic' => ['Sigur Rós — Ágætis byrjun', 'sigur ros agaetis byrjun'];
        yield 'Cyrillic is spelled out' => ['Тату', 'tatu'];
    }

    #[DataProvider('accented')]
    #[RequiresPhpExtension('intl')]
    public function test_accents_come_off(string $name, string $expected): void
    {
        $this->assertSame($expected, SearchText::normalise($name));
    }
}
