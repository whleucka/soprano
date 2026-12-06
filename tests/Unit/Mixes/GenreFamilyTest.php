<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mixes;

use App\Mixes\ArtistRadio;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArtistRadio::class)]
final class GenreFamilyTest extends TestCase
{
    public function test_a_genre_is_in_the_family_by_a_whole_word(): void
    {
        $words = ['progressive', 'rock'];

        $this->assertTrue(ArtistRadio::inFamily('Progressive Metal', $words));
        $this->assertTrue(ArtistRadio::inFamily('Punk Rock', $words));
        $this->assertTrue(ArtistRadio::inFamily('ROCK', $words), 'case does not matter, as in MariaDB');
        $this->assertTrue(ArtistRadio::inFamily('Rock/Pop', $words));
        $this->assertFalse(ArtistRadio::inFamily('Rockabilly', $words));
        $this->assertFalse(ArtistRadio::inFamily('Pop', $words));
        $this->assertFalse(ArtistRadio::inFamily(null, $words));
        $this->assertFalse(ArtistRadio::inFamily('Rock', []));
    }
}
