<?php

declare(strict_types=1);

namespace App\Player;

use App\Repositories\PreferenceRepository;

/**
 * A listener's player defaults, kept as preferences: how a first queue
 * starts (shuffle, repeat), whether tracks crossfade, and what the stream
 * sends (data saver, encodes at all). PlayerSession and Playback read them.
 * Whether others see what they play is set on the same screen.
 */
final readonly class PlayerSettings
{
    public const SHUFFLE = 'default_shuffle';

    public const REPEAT = 'default_repeat';

    public const CROSSFADE = 'crossfade';

    public const DATA_SAVER = Playback::DATA_SAVER;

    public const TRANSCODE = Playback::PREFERENCE;

    public const SHARE_LISTENING = PreferenceRepository::SHARE_LISTENING;

    public function __construct(private PreferenceRepository $preferences) {}

    /** @return array{shuffle: bool, repeat: string, crossfade: bool, data_saver: bool, transcode: bool, share_listening: bool} */
    public function of(int $userId): array
    {
        $all = $this->preferences->all($userId);
        $repeat = (string) ($all[self::REPEAT] ?? Queue::REPEAT_OFF);

        return [
            'shuffle' => ($all[self::SHUFFLE] ?? '0') === '1',
            'repeat' => in_array($repeat, Queue::REPEAT_MODES, true) ? $repeat : Queue::REPEAT_OFF,
            'crossfade' => ($all[self::CROSSFADE] ?? '0') === '1',
            'data_saver' => ($all[self::DATA_SAVER] ?? '0') === '1',
            // On unless turned off, as Playback reads it: without an encode a
            // lossless track stalls on a weak connection.
            'transcode' => ($all[self::TRANSCODE] ?? '1') !== '0',
            'share_listening' => ($all[self::SHARE_LISTENING] ?? '1') !== '0',
        ];
    }

    public function sharesListening(int $userId): bool
    {
        return $this->preferences->get($userId, self::SHARE_LISTENING, '1') !== '0';
    }

    /** Apart from save(): the import sets the player's defaults and has no say in this. */
    public function shareListening(int $userId, bool $share): void
    {
        $this->preferences->set($userId, self::SHARE_LISTENING, $share ? '1' : '0');
    }

    /** A repeat mode this does not know is saved as off. */
    public function save(int $userId, bool $shuffle, string $repeat, bool $crossfade, bool $dataSaver, bool $transcode): void
    {
        $this->preferences->set($userId, self::SHUFFLE, $shuffle ? '1' : '0');
        $this->preferences->set($userId, self::REPEAT, in_array($repeat, Queue::REPEAT_MODES, true) ? $repeat : Queue::REPEAT_OFF);
        $this->preferences->set($userId, self::CROSSFADE, $crossfade ? '1' : '0');
        $this->preferences->set($userId, self::DATA_SAVER, $dataSaver ? '1' : '0');
        $this->preferences->set($userId, self::TRANSCODE, $transcode ? '1' : '0');
    }
}
