<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The conventions in AGENTS.md that drifted while nothing checked them.
 */
#[CoversNothing]
final class ConventionsTest extends TestCase
{
    /**
     * Where SQL may be written, as AGENTS.md lists it. Console holds the
     * generators, which read the schema; Providers binds the connection.
     */
    private const SQL_FOLDERS = ['Repositories', 'Admin', 'Mixes', 'Listening', 'Health', 'Import', 'Console', 'Providers'];

    /** Files outside those folders that take the connection, each with its reason. */
    private const SQL_FILES = [
        // One transaction across every table a listener's rows are in.
        'Auth/AccountDeletion.php',
        // Writes no SQL: hands the connection to the health checks.
        'Controllers/Api/StatusController.php',
    ];

    private static string $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(__DIR__, 2);
    }

    public function test_sql_is_written_only_where_agents_md_says(): void
    {
        $outside = [];

        foreach (self::files('src', 'php') as $path) {
            $relative = substr($path, strlen(self::$root . '/src/'));
            $folder = explode('/', $relative)[0];

            if (in_array($folder, self::SQL_FOLDERS, true) || in_array($relative, self::SQL_FILES, true)) {
                continue;
            }

            if (str_contains((string) file_get_contents($path), 'ConnectionInterface')) {
                $outside[] = $relative;
            }
        }

        $this->assertSame([], $outside, 'SQL belongs in a repository (src/Repositories). If this is a report or a mix that writes its own query, say so in AGENTS.md and add its folder to SQL_FOLDERS.');
    }

    public function test_no_comment_names_a_build_phase(): void
    {
        $tagged = [];

        foreach ([...self::files('src', 'php'), ...self::files('views', 'php'), ...self::files('public/js', 'js')] as $path) {
            if (str_contains($path, '/vendor/')) {
                continue;
            }

            // P1 to P9 with an optional letter (P6e), not Wikidata's P18.
            if (preg_match_all('/\bP[1-9][a-z]?\b/', (string) file_get_contents($path), $m) > 0) {
                $tagged[] = substr($path, strlen(self::$root) + 1) . ': ' . implode(', ', array_unique($m[0]));
            }
        }

        $this->assertSame([], $tagged, 'A phase is SPEC.md\'s, not the code\'s: say what the code does now, without which phase made it.');
    }

    /**
     * A hash in a route is checked by the router, so a controller never sees
     * a malformed one: `{hash:[0-9a-f]{32}}`, not `{hash}`.
     */
    public function test_a_hash_in_a_route_carries_its_pattern(): void
    {
        $bare = [];

        foreach (self::files('src/Controllers', 'php') as $path) {
            preg_match_all("/#\[Route\('([^']*\{(?:hash|episode)\}[^']*)'/", (string) file_get_contents($path), $m);

            foreach ($m[1] as $route) {
                $bare[] = basename($path) . ': ' . $route;
            }
        }

        $this->assertSame([], $bare, 'Give the parameter its pattern, {hash:[0-9a-f]{32}}, and the controller no Identity::isHash() check.');
    }

    /** @return list<string> */
    private static function files(string $dir, string $extension): array
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$root . '/' . $dir, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                $found[] = $file->getPathname();
            }
        }

        sort($found);

        return $found;
    }
}
