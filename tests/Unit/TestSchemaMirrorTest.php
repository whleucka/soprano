<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Tests\Support\TestSchema;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Every table a migration creates has a mirror in TestSchema. Nothing else
 * notices when one is missing: a suite that never touches the table passes,
 * and the first test that does fails with "no such table", far from the
 * migration that should have brought it.
 *
 * Tables only. Columns are not compared, because the two dialects spell
 * types differently and a column check would have to translate them.
 */
#[CoversNothing]
final class TestSchemaMirrorTest extends TestCase
{
    public function test_every_migrated_table_is_mirrored(): void
    {
        $migrated = [];

        foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [] as $file) {
            preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`?(\w+)`?/i', (string) file_get_contents($file), $m);
            array_push($migrated, ...$m[1]);
        }

        $mirrored = TestSchema::connect()
            ->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            ->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertNotEmpty($migrated);
        $this->assertSame([], array_values(array_diff($migrated, $mirrored)), 'Mirror these in tests/Support/TestSchema.php');
    }
}
