<?php

declare(strict_types=1);

namespace App\Player;

use App\Library\Identity;
use Psr\Log\LoggerInterface;

/**
 * What the browser's player reports about playback, written to the app log.
 *
 * The failure this exists for ("it just stopped") happens in a browser on
 * someone's phone, where a console warning is never read. The player sends
 * the media element's state on every event that can end playback, and the
 * line lands beside the request that served the audio: every log line
 * carries the request id, whose access line has the IP and user agent.
 *
 * Closed lists and clamped numbers only. Anyone with a session can reach the
 * endpoint, and a diagnostic log is worthless if a third party can write
 * whatever they like into it.
 */
final class ClientLog
{
    /** The events the player may report. Anything else is dropped. */
    public const EVENTS = [
        // Media element events that can end or interrupt playback.
        'pause', 'play', 'playing', 'ended', 'stalled', 'waiting',
        'suspend', 'abort', 'emptied', 'error',
        // The page and the OS: a phone freezing a background tab, or the
        // screen locking, stops the timers a crossfade rides on.
        'visibility', 'pagehide', 'freeze', 'resume',
        // Bluetooth earbuds connecting or dropping show as a device change.
        'devicechange', 'ctxstate',
        // Reported by the player itself.
        'stall-detected', 'crossfade-stalled', 'autoplay-blocked', 'preload-adopted',
        'advance-retry', 'advance-recovered', 'start-stalled', 'load-retry',
    ];

    private const DAY_MS = 86_400_000;

    public function __construct(private readonly LoggerInterface $log) {}

    /**
     * False for an event not on the list, which is not logged.
     *
     * @param array<string, mixed> $fields as the player sends them
     */
    public function record(int $userId, array $fields): bool
    {
        $event = is_string($fields['e'] ?? null) ? $fields['e'] : '';

        if (!in_array($event, self::EVENTS, true)) {
            return false;
        }

        $int = static function (string $key, int $max) use ($fields): ?int {
            $value = $fields[$key] ?? null;

            return is_numeric($value) ? max(0, min($max, (int) $value)) : null;
        };
        $one = static fn (string $key, array $allowed): ?string => in_array($fields[$key] ?? null, $allowed, true) ? (string) $fields[$key] : null;
        $hash = is_string($fields['h'] ?? null) && Identity::isHash($fields['h']) ? $fields['h'] : null;
        $note = is_string($fields['n'] ?? null) ? substr((string) preg_replace('/[^\w .:-]/', '', $fields['n']), 0, 120) : null;

        $context = array_filter([
            'user' => $userId,
            'track' => $hash,
            'type' => $one('ty', ['track', 'radio', 'podcast']),
            // Where in the track: a stop mid-song and a stall at the end are
            // different bugs with the same symptom.
            'position_ms' => $int('t', self::DAY_MS),
            'duration_ms' => $int('d', self::DAY_MS),
            'paused' => $int('pa', 1),
            // Whether the element still had audio buffered: "the network
            // died" against "something paused us".
            'ready_state' => $int('rs', 4),
            'network_state' => $int('ns', 2),
            'error_code' => $int('ec', 4),
            'muted' => $int('mu', 1),
            'volume' => $int('vo', 100),
            'visible' => $int('vis', 1),
            'crossfade' => $int('xf', 1),
            'audio_context' => $one('ctx', ['running', 'suspended', 'closed', 'interrupted']),
            // Set only when the page's own controls did it. On a pause, its
            // absence is the signal: something outside the page stopped play.
            'ui' => $int('ui', 1),
            'note' => $note === '' ? null : $note,
            // How long before the batch was sent it happened: events travel
            // together, so their own moment would otherwise be lost.
            'ago_ms' => $int('ag', self::DAY_MS),
        ], static fn (mixed $value): bool => $value !== null);

        $this->log->info("Player: {$event}", $context);

        return true;
    }
}
