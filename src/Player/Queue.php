<?php

declare(strict_types=1);

namespace App\Player;

use Random\Randomizer;

/**
 * One browser's play queue: track ids, the position, the shuffle walk and the
 * repeat mode. Immutable: every change returns a new queue, which
 * PlayerSession keeps in the session.
 *
 * Ported from Echo's PlaylistService with its rules intact. Echo kept whole
 * track rows in the session; this keeps ids, and the player looks up what to
 * show.
 *
 * With shuffle on, $order is a walk over every position, dealt with the
 * current track first. next/prev follow it, so prev is real history and
 * nothing repeats until the whole walk has played. Every change to the list
 * keeps the walk pointing at the same tracks.
 */
final readonly class Queue
{
    public const REPEAT_OFF = 'off';
    public const REPEAT_ALL = 'all';
    public const REPEAT_ONE = 'one';
    public const REPEAT_MODES = [self::REPEAT_OFF, self::REPEAT_ALL, self::REPEAT_ONE];

    /**
     * @param list<int> $tracks
     * @param list<int>|null $order positions in $tracks, in playing order; null without shuffle
     */
    public function __construct(
        public array $tracks = [],
        public int $index = 0,
        public bool $shuffle = false,
        public string $repeat = self::REPEAT_OFF,
        public ?array $order = null,
        public ?string $source = null,
    ) {}

    /** The track playing, or null for an empty queue. */
    public function current(): ?int
    {
        return $this->tracks[$this->index] ?? null;
    }

    public function count(): int
    {
        return count($this->tracks);
    }

    /**
     * A new list of tracks, as when an album or an artist is played. Shuffle
     * and repeat are kept; with shuffle on, a fresh walk is dealt.
     *
     * @param list<int> $tracks
     */
    public function replace(array $tracks, int $index = 0, ?string $source = null, ?Randomizer $random = null): self
    {
        $tracks = array_values($tracks);
        $index = max(0, min($index, count($tracks) - 1));

        return new self($tracks, $index, $this->shuffle, $this->repeat, $this->shuffle ? $this->deal(count($tracks), $index, $random) : null, $source);
    }

    /**
     * Move on. $auto is a natural end of track, where the repeat mode has its
     * say: 'one' plays the same track again, 'all' wraps, 'off' stops at the
     * end. Pressing next or prev always goes somewhere, and wraps.
     *
     * @return array{0: self, 1: ?int} the queue after, and the track to play (null: stop)
     */
    public function advance(bool $forward = true, bool $auto = false): array
    {
        // Worked out once: a walk dealt again here would not be the one the
        // move was made along.
        $walk = $this->walk();
        $target = $this->target($forward, $auto, $walk);

        if ($target === null) {
            return [$this, null];
        }

        // Written straight: the walk already covers the move, and re-dealing
        // it here would lose the history prev walks back through.
        return [$this->with(index: $target, order: $walk), $this->tracks[$target]];
    }

    /** The track a natural end would move to, without moving: what the player preloads. */
    /**
     * The positions either side of the current one, in the order they play:
     * what has played this time through, and what is still to come. With
     * shuffle on that is the walk, not the list. The queue page lists them.
     *
     * @return array{earlier: list<int>, upcoming: list<int>}
     */
    public function around(): array
    {
        if ($this->tracks === []) {
            return ['earlier' => [], 'upcoming' => []];
        }

        $walk = $this->walk();
        $at = array_search($this->index, $walk, true);
        $at = $at === false ? 0 : $at;

        return ['earlier' => array_slice($walk, 0, $at), 'upcoming' => array_slice($walk, $at + 1)];
    }

    /** Only the track playing: the rest let go, as "clear the queue" does. */
    public function keepCurrent(): self
    {
        $current = $this->current();

        return $current === null ? $this : new self([$current], 0, $this->shuffle, $this->repeat, $this->shuffle ? [0] : null, $this->source);
    }

    public function peekNext(): ?int
    {
        $target = $this->target(true, true, $this->walk());

        return $target === null ? null : $this->tracks[$target];
    }

    /**
     * Jump to a position the listener picked. With shuffle on, the walk is
     * dealt again from there: the old walk knows nothing of the jump, and
     * keeping it would replay some tracks and skip others, or end the queue
     * early when the picked track sat last in it.
     */
    public function jump(int $index, ?Randomizer $random = null): self
    {
        if (!isset($this->tracks[$index])) {
            return $this;
        }

        return $this->with(index: $index, order: $this->shuffle ? $this->deal($this->count(), $index, $random) : $this->order);
    }

    /**
     * Make a track played from outside the queue (a search result, a track
     * page) the current one, so that what follows it is the queue and not
     * whatever a stale index pointed at. An empty queue becomes that track;
     * a queued track is jumped to; anything else goes in after the current
     * track and becomes current, so prev still walks back into the queue.
     */
    public function playOne(int $track, ?Randomizer $random = null): self
    {
        if ($this->current() === $track) {
            return $this;
        }

        if ($this->tracks === []) {
            return $this->replace([$track], 0, $this->source, $random);
        }

        $at = array_search($track, $this->tracks, true);

        if ($at !== false) {
            return $this->jump($at, $random);
        }

        return $this->add($track, next: true)->jump($this->index + 1, $random);
    }

    /** "Play next" puts a track after the current one; otherwise it goes at the end. */
    public function add(int $track, bool $next = false): self
    {
        if ($this->tracks === []) {
            return $this->replace([$track], 0, $this->source);
        }

        $at = $next ? $this->index + 1 : $this->count();
        $tracks = $this->tracks;
        array_splice($tracks, $at, 0, [$track]);
        $order = $this->order;

        if ($order !== null) {
            $order = array_map(static fn (int $i): int => $i >= $at ? $i + 1 : $i, $order);

            if ($next) {
                $pos = array_search($this->index, $order, true);
                array_splice($order, ($pos === false ? 0 : $pos) + 1, 0, [$at]);
            } else {
                $order[] = $at;
            }
        }

        return $this->with(tracks: $tracks, order: $order);
    }

    /**
     * Adds those not queued yet, at the end, in the order given.
     *
     * @param list<int> $tracks
     */
    public function addMany(array $tracks): self
    {
        $queued = array_flip($this->tracks);
        $new = [];

        foreach ($tracks as $track) {
            if (!isset($queued[$track])) {
                $queued[$track] = true;
                $new[] = $track;
            }
        }

        if ($new === []) {
            return $this;
        }

        $order = $this->order === null ? null : [...$this->order, ...range($this->count(), $this->count() + count($new) - 1)];

        return $this->with(tracks: [...$this->tracks, ...$new], order: $order);
    }

    /**
     * Removes every copy of these tracks. Removing the one playing leaves the
     * position on whatever slid into its place.
     *
     * @param list<int> $tracks
     */
    public function remove(array $tracks): self
    {
        $drop = array_flip($tracks);
        $kept = $moved = $removed = [];

        foreach ($this->tracks as $i => $track) {
            $moved[$i] = count($kept);

            if (isset($drop[$track])) {
                $removed[$i] = true;
            } else {
                $kept[] = $track;
            }
        }

        if ($removed === []) {
            return $this;
        }

        $index = max(0, min($moved[$this->index] ?? 0, count($kept) - 1));
        $order = $this->order === null ? null : array_values(array_map(
            static fn (int $i): int => $moved[$i],
            array_filter($this->order, static fn (int $i): bool => !isset($removed[$i])),
        ));

        return $this->with(tracks: $kept, index: $index, order: $order);
    }

    /** On deals a walk starting at the current track; off throws the walk away. */
    public function toggleShuffle(?Randomizer $random = null): self
    {
        return $this->withShuffle(!$this->shuffle, $random);
    }

    public function withShuffle(bool $shuffle, ?Randomizer $random = null): self
    {
        $order = $shuffle ? $this->deal($this->count(), $this->index, $random) : null;

        return new self($this->tracks, $this->index, $shuffle, $this->repeat, $order, $this->source);
    }

    /** off → all → one → off. */
    public function cycleRepeat(): self
    {
        $at = array_search($this->repeat, self::REPEAT_MODES, true);

        return $this->withRepeat(self::REPEAT_MODES[($at === false ? 0 : $at + 1) % count(self::REPEAT_MODES)]);
    }

    public function withRepeat(string $repeat): self
    {
        $repeat = in_array($repeat, self::REPEAT_MODES, true) ? $repeat : self::REPEAT_OFF;

        return new self($this->tracks, $this->index, $this->shuffle, $repeat, $this->order, $this->source);
    }

    /** @return array{tracks: list<int>, index: int, shuffle: bool, repeat: string, order: list<int>|null, source: ?string} */
    public function toArray(): array
    {
        return [
            'tracks' => $this->tracks,
            'index' => $this->index,
            'shuffle' => $this->shuffle,
            'repeat' => $this->repeat,
            'order' => $this->order,
            'source' => $this->source,
        ];
    }

    /**
     * From what toArray() stored. Anything malformed (an older shape, a
     * hand-edited session) is an empty queue rather than an error.
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || !is_array($data['tracks'] ?? null)) {
            return new self();
        }

        $tracks = array_values(array_map(intval(...), array_filter($data['tracks'], is_numeric(...))));
        $order = is_array($data['order'] ?? null) ? array_values(array_map(intval(...), $data['order'])) : null;
        $repeat = is_string($data['repeat'] ?? null) && in_array($data['repeat'], self::REPEAT_MODES, true) ? $data['repeat'] : self::REPEAT_OFF;
        $source = is_string($data['source'] ?? null) ? $data['source'] : null;

        return new self($tracks, max(0, min((int) ($data['index'] ?? 0), max(0, count($tracks) - 1))), (bool) ($data['shuffle'] ?? false), $repeat, $order, $source);
    }

    /** The position the move lands on, or null to stop. */
    /** @param list<int> $walk */
    private function target(bool $forward, bool $auto, array $walk): ?int
    {
        $count = $this->count();

        if ($count === 0) {
            return null;
        }

        if ($auto && $this->repeat === self::REPEAT_ONE) {
            return $this->index;
        }

        if ($count === 1) {
            return $auto && $this->repeat === self::REPEAT_ALL ? $this->index : null;
        }

        $stopAtEnds = $auto && $this->repeat !== self::REPEAT_ALL;

        if ($this->shuffle) {
            $pos = array_search($this->index, $walk, true);
            $next = ($pos === false ? 0 : $pos) + ($forward ? 1 : -1);

            return $stopAtEnds && ($next < 0 || $next >= $count) ? null : $walk[($next + $count) % $count];
        }

        $next = $this->index + ($forward ? 1 : -1);

        return $stopAtEnds && ($next < 0 || $next >= $count) ? null : ($next + $count) % $count;
    }

    /**
     * The shuffle walk, or the plain one. A walk that no longer covers the
     * list (it should always) is dealt again rather than trusted.
     *
     * @return list<int>
     */
    private function walk(): array
    {
        if (!$this->shuffle) {
            return range(0, max(0, $this->count() - 1));
        }

        return $this->order !== null && count($this->order) === $this->count()
            ? $this->order
            : ($this->deal($this->count(), $this->index) ?? []);
    }

    /**
     * A shuffled walk over $count positions with $first leading, or null
     * when there is nothing to walk.
     *
     * @return list<int>|null
     */
    private function deal(int $count, int $first, ?Randomizer $random = null): ?array
    {
        if ($count === 0) {
            return null;
        }

        $rest = array_values(array_diff(range(0, $count - 1), [$first]));

        return [$first, ...($random ?? new Randomizer())->shuffleArray($rest)];
    }

    /**
     * @param list<int>|null $tracks
     * @param list<int>|null $order
     */
    private function with(?array $tracks = null, ?int $index = null, ?array $order = null): self
    {
        return new self(
            $tracks ?? $this->tracks,
            $index ?? $this->index,
            $this->shuffle,
            $this->repeat,
            $this->shuffle ? ($order ?? $this->order) : null,
            $this->source,
        );
    }
}
