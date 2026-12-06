<?php

declare(strict_types=1);

namespace App\Podcasts;

/**
 * ListenNotes could not answer: switched off, out of quota, refusing the
 * key, or not reachable. The message is what a listener is told.
 */
final class Unavailable extends \RuntimeException
{
    public static function off(): self
    {
        return new self('Podcast search is off: this server has no ListenNotes key.');
    }

    public static function quota(): self
    {
        return new self("This month's podcast searches are used up. Liked shows and your episodes in progress still work.");
    }

    public static function refused(): self
    {
        return new self('ListenNotes refused this server\'s key. Whoever runs Soprano needs to check LISTENNOTES_KEY.');
    }

    public static function down(): self
    {
        return new self('ListenNotes is not answering right now. Try again in a little while.');
    }
}
