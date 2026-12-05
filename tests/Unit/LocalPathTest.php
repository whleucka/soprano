<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Controllers\LibraryController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Where a heart may send a listener back to: a path on this site, nothing else. */
#[CoversClass(LibraryController::class)]
final class LocalPathTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function paths(): iterable
    {
        yield 'a page' => ['/album/abc', true];
        yield 'with a query and fragment' => ['/search?q=a%20b#tracks', true];
        yield 'the root' => ['/', true];
        yield 'empty' => ['', false];
        yield 'relative' => ['album/abc', false];
        yield 'absolute URL' => ['https://evil.example/', false];
        yield 'protocol-relative' => ['//evil.example', false];
        yield 'backslash host' => ['/\\evil.example', false];
        yield 'backslash later' => ['/a\\b', false];
        yield 'header injection' => ["/a\r\nLocation: //evil", false];
        yield 'trailing newline' => ["/a\n", false];
        yield 'too long' => ['/' . str_repeat('a', 2000), false];
    }

    #[DataProvider('paths')]
    public function test_only_a_path_on_this_site_is_followed(string $path, bool $local): void
    {
        $this->assertSame($local, LibraryController::isLocalPath($path));
    }
}
