<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Library\Identity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The hashes are Echo's. These pin them to values worked out by hand from
 * Echo's SyncService, so a change that would break the P8 import, or every
 * link to an artist or album, fails here first.
 */
#[CoversClass(Identity::class)]
final class IdentityTest extends TestCase
{
    public function test_a_hash_is_32_lowercase_hex_digits_as_every_identity_makes_it(): void
    {
        $this->assertTrue(Identity::isHash(Identity::track('a/b.flac')));
        $this->assertTrue(Identity::isHash(Identity::artist('Björk')));
        $this->assertTrue(Identity::isHash(Identity::album('A', 'B', '2001', '')));

        foreach (['', str_repeat('a', 31), str_repeat('a', 33), strtoupper(md5('x')), md5('x') . "\n", 'g' . str_repeat('a', 31), '../' . md5('x')] as $bad) {
            $this->assertFalse(Identity::isHash($bad), var_export($bad, true));
        }
    }

    public function test_an_artist_is_its_name_lowercased_with_whitespace_collapsed(): void
    {
        $this->assertSame(md5('the prodigy'), Identity::artist('  The   Prodigy '));
    }

    public function test_an_album_is_artist_title_and_year_as_tagged(): void
    {
        $this->assertSame(md5('trivium|crown in the grave|'), Identity::album('Trivium', 'Crown in the Grave', '', ''));
        $this->assertSame(md5('50 cent|greatest hits|2008'), Identity::album('50 Cent', 'Greatest Hits', '2008', ''));
    }

    public function test_a_musicbrainz_release_id_names_the_album_outright(): void
    {
        $mbid = 'b8f5a2b4-3e4e-4f8e-9a6b-1c2d3e4f5a6b';

        $this->assertSame(md5($mbid), Identity::album('Anyone', 'Anything', '1999', $mbid));
    }

    public function test_a_track_is_its_path_under_the_root(): void
    {
        $this->assertSame(md5('Comp/01 Song X.flac'), Identity::track('Comp/01 Song X.flac'));
    }

    public function test_the_spellings_of_various_artists(): void
    {
        foreach (['VA', 'v.a.', 'V/A', 'Various', ' various  artists '] as $name) {
            $this->assertTrue(Identity::isVariousArtists($name), $name);
        }

        $this->assertFalse(Identity::isVariousArtists('Vanilla Ice'));
    }
}
