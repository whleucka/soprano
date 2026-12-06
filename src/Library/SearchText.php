<?php

declare(strict_types=1);

namespace App\Library;

/**
 * A name as search compares it: lower case, accents taken off, and anything
 * that is not a letter or a digit made a single space. "Beyoncé" and
 * "BEYONCE" are both "beyonce"; "AC/DC" is "ac dc", as is a search for "ac-dc".
 *
 * The library stores this beside each name (tracks.search_title,
 * albums.search_title, artists.search_name) and a search normalises its query
 * the same way, so the match is one LIKE that means the same on MariaDB and
 * on the sqlite the tests run on. It also leaves no % or _ in a query: they
 * are not letters, so a search for "%" is a search for nothing.
 */
final class SearchText
{
    private static ?\Transliterator $fold = null;

    private static bool $looked = false;

    public static function normalise(string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            return '';
        }

        $folded = self::fold()?->transliterate($text);
        $text = is_string($folded) ? $folded : mb_strtolower($text);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }

    /**
     * intl's Latin-ASCII folds accents and ligatures ("Æ" to "ae", "ß" to
     * "ss"). Without intl a name is only lower-cased, which still matches
     * itself; the php image has it.
     */
    private static function fold(): ?\Transliterator
    {
        if (!self::$looked) {
            self::$looked = true;
            self::$fold = class_exists(\Transliterator::class)
                ? \Transliterator::create('Any-Latin; Latin-ASCII; Lower()')
                : null;
        }

        return self::$fold;
    }
}
