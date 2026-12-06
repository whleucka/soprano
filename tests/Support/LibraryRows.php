<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Library\SearchText;
use PDO;

/**
 * Library rows for a flow test, written as the sync would write them, search
 * text included. Hashes are md5 of the name given, so a test can find them.
 */
final class LibraryRows
{
    public function __construct(private readonly PDO $pdo) {}

    public function artist(int $id, string $name, ?string $image = null): void
    {
        $this->pdo->prepare('INSERT INTO artists (id, hash, name, search_name, image) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, md5("artist:{$name}"), $name, SearchText::normalise($name), $image]);
    }

    public function album(int $id, int $artistId, string $title, ?int $year = null, ?string $genre = null, ?string $cover = null): void
    {
        $this->pdo->prepare('INSERT INTO albums (id, hash, artist_id, title, search_title, year, genre, cover) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, md5("album:{$title}"), $artistId, $title, SearchText::normalise($title), $year, $genre, $cover]);
    }

    public function track(int $id, int $albumId, int $artistId, string $title, int $number = 1, int $lengthMs = 180_000): void
    {
        $this->pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, search_title, track_number, length_ms)
                             VALUES (?, ?, ?, ?, ?, 1, 1, 'audio/mpeg', ?, ?, ?, ?)")
            ->execute([$id, md5("track:{$title}"), $albumId, $artistId, "t{$id}.mp3", $title, SearchText::normalise($title), $number, $lengthMs]);
    }

    /** A play by a listener at a UTC time; a null ms_played is a play still open. */
    public function play(int $trackId, int $userId, string $at, ?int $msPlayed = 120_000, ?int $skipped = 0): void
    {
        $this->pdo->prepare('INSERT INTO track_plays (track_id, user_id, ms_played, skipped, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$trackId, $userId, $msPlayed, $skipped, $at]);
    }

    public function like(int $trackId, int $userId, string $at): void
    {
        $this->pdo->prepare('INSERT INTO track_likes (user_id, track_id, created_at) VALUES (?, ?, ?)')->execute([$userId, $trackId, $at]);
    }
}
