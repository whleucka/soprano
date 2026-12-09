<?php

declare(strict_types=1);

namespace App\Library;

/**
 * How a file, an artist and an album are told apart: the hashes that become
 * their keys and their URLs.
 *
 * Artist and album hashes are Echo's, byte for byte, so the Echo import matches
 * old rows to new ones without a lookup table. Change one and every link to an
 * artist or album changes with it.
 */
final class Identity
{
    public const VARIOUS_ARTISTS = 'Various Artists';

    /** The spellings rips use for a compilation's album artist. */
    private const VARIOUS = ['va', 'v.a.', 'v/a', 'various', 'various artists'];

    /**
     * Whether $value has a hash's shape: 32 lowercase hex digits, as md5()
     * writes them. Checked before a hash from a URL or a form reaches a query,
     * so anything else is a 404 without one. ListenNotes' episode ids share
     * the shape and are checked the same way.
     */
    public static function isHash(string $value): bool
    {
        // D: without it $ also matches before a trailing newline, and a hash
        // with one on would reach a query, or a log line.
        return preg_match('/^[0-9a-f]{32}$/D', $value) === 1;
    }

    /** A track: its path under the library root. A rename is a new track. */
    public static function track(string $relativePath): string
    {
        return md5($relativePath);
    }

    public static function artist(string $name): string
    {
        return md5(self::normalize($name));
    }

    /**
     * A MusicBrainz release id names the album outright. Without one, the
     * album artist, title and the year exactly as tagged: two pressings of an
     * album in different years stay two albums.
     */
    public static function album(string $albumArtist, string $title, string $yearTag, string $mbid): string
    {
        if ($mbid !== '') {
            return md5($mbid);
        }

        return md5(self::normalize($albumArtist) . '|' . self::normalize($title) . '|' . self::normalize($yearTag));
    }

    public static function isVariousArtists(string $name): bool
    {
        return in_array(self::normalize($name), self::VARIOUS, true);
    }

    private static function normalize(string $value): string
    {
        return strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));
    }
}
