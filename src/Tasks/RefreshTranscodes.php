<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Jobs\EncodeTrack;
use App\Library\Transcoder;
use App\Repositories\TrackRepository;
use App\Repositories\TrackTranscodeRepository;
use Hydra\Queue\Contracts\QueueInterface;
use Hydra\Scheduler\Contracts\TaskInterface;

/**
 * Nightly: queues the encodes that are missing or stale (a retagged file, a
 * gain learned since), and deletes encodes whose track is gone. The sync's
 * event covers new tracks; this covers everything else.
 *
 * Five hundred a night, at about four seconds an encode on Echo's server,
 * is half an hour of the worker. A larger backlog drains over several nights,
 * or at once with soprano:transcode.
 */
final class RefreshTranscodes implements TaskInterface
{
    public const PER_NIGHT = 500;

    public function __construct(
        private readonly TrackTranscodeRepository $transcodes,
        private readonly TrackRepository $tracks,
        private readonly Transcoder $transcoder,
        private readonly QueueInterface $queue,
    ) {}

    public function run(): void
    {
        foreach ($this->transcodes->due(self::PER_NIGHT) as $id) {
            $this->queue->push(EncodeTrack::class, ['track' => $id]);
        }

        $tracks = $this->tracks->index();

        foreach ($this->transcoder->cached() as $hash) {
            if (!isset($tracks[$hash])) {
                $this->transcoder->forget($hash);
            }
        }
    }
}
