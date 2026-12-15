<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * A search term matched with LIKE, as the searches outside the library
 * (people, stations, podcasts, playlists) do it: case-insensitive, and the
 * term's own `%` and `_` matched as themselves. `_` is in usernames, and an
 * unescaped `%` would make a search a full scan on demand.
 *
 * The library's tracks, albums and artists match their SearchText columns
 * instead (SearchRepository), which fold accents and punctuation too.
 */
final class Like
{
    public const ESCAPE = '!';

    /** `{$column}` matching a pattern from contains() or startsWith(), case folded on both sides. */
    public static function condition(string $column): string
    {
        return "LOWER({$column}) LIKE LOWER(?) ESCAPE '" . self::ESCAPE . "'";
    }

    public static function contains(string $term): string
    {
        return '%' . self::escape($term) . '%';
    }

    public static function startsWith(string $term): string
    {
        return self::escape($term) . '%';
    }

    /**
     * An ORDER BY term over $column: the term itself first, then what starts
     * with it, then the rest. Binds rankParams().
     */
    public static function rank(string $column): string
    {
        return "CASE WHEN LOWER({$column}) = LOWER(?) THEN 0 WHEN " . self::condition($column) . ' THEN 1 ELSE 2 END';
    }

    /** @return array{string, string} */
    public static function rankParams(string $term): array
    {
        return [$term, self::startsWith($term)];
    }

    private static function escape(string $term): string
    {
        return strtr($term, [self::ESCAPE => self::ESCAPE . self::ESCAPE, '%' => self::ESCAPE . '%', '_' => self::ESCAPE . '_']);
    }
}
