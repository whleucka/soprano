<?php

declare(strict_types=1);

namespace App\Player;

use App\Repositories\PreferenceRepository;
use Hydra\Session\Contracts\SessionInterface;

/**
 * Where a browser's queue is kept between requests: the session, as Echo
 * kept it. A first queue takes the listener's saved shuffle and repeat
 * defaults (the `default_shuffle` and `default_repeat` preferences).
 *
 * It also remembers the last "now playing" answer, and which play the last
 * natural end came from, so a retried end of track does not move the queue
 * twice (see Player::move).
 */
final class PlayerSession
{
    private const QUEUE = 'player.queue';
    private const NOW = 'player.now';
    private const LAST_ENDED = 'player.last_ended';

    public function __construct(
        private readonly SessionInterface $session,
        private readonly PreferenceRepository $preferences,
    ) {}

    public function queue(int $userId): Queue
    {
        if ($this->session->has(self::QUEUE)) {
            return Queue::fromArray($this->session->get(self::QUEUE));
        }

        return (new Queue())
            ->withShuffle($this->preferences->get($userId, 'default_shuffle', '0') === '1')
            ->withRepeat((string) $this->preferences->get($userId, 'default_repeat', Queue::REPEAT_OFF));
    }

    /**
     * New defaults reach the queue this browser is playing too, as Echo's
     * did: a listener who turns shuffle on expects it on now. Shuffle is
     * only redealt when it changes, so saving the form keeps the order.
     */
    public function applyDefaults(bool $shuffle, string $repeat): void
    {
        if (!$this->session->has(self::QUEUE)) {
            return;
        }

        $queue = Queue::fromArray($this->session->get(self::QUEUE));

        if ($queue->shuffle !== $shuffle) {
            $queue = $queue->withShuffle($shuffle);
        }

        $this->save($queue->withRepeat($repeat));
    }

    public function save(Queue $queue): void
    {
        $this->session->set(self::QUEUE, $queue->toArray());
    }

    /** @return array<string, mixed>|null */
    public function now(): ?array
    {
        $now = $this->session->get(self::NOW);

        return is_array($now) ? $now : null;
    }

    /** @param array<string, mixed>|null $now */
    public function setNow(?array $now): void
    {
        $this->session->set(self::NOW, $now);
    }

    /** True the first time a play's natural end is reported; false for a retry of it. */
    public function firstEndOf(int $playId): bool
    {
        if ($this->session->get(self::LAST_ENDED) === $playId) {
            return false;
        }

        $this->session->set(self::LAST_ENDED, $playId);

        return true;
    }
}
