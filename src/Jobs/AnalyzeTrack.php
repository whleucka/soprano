<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Config\LibraryConfig;
use App\Library\Essentia;
use App\Repositories\TrackFeatureRepository;
use App\Repositories\TrackRepository;
use Hydra\Queue\Contracts\JobInterface;
use Hydra\Queue\Contracts\QueueInterface;

/**
 * Essentia's features for one track, recorded once. Its loudness is the
 * gain for a track without a ReplayGain tag, so the track's encode check is
 * queued right after: Echo waited for a nightly "regain" job to notice.
 */
final class AnalyzeTrack implements JobInterface
{
    public function __construct(
        private readonly TrackRepository $tracks,
        private readonly TrackFeatureRepository $features,
        private readonly Essentia $essentia,
        private readonly LibraryConfig $library,
        private readonly QueueInterface $queue,
    ) {}

    public function handle(array $payload): void
    {
        $id = (int) ($payload['track'] ?? 0);
        $track = $this->tracks->find($id);
        $file = $track === null ? '' : "{$this->library->path}/{$track->path}";

        if ($track === null || $this->features->analysed($id) || !is_file($file)) {
            return;
        }

        $this->features->record($id, $this->essentia->analyze($file));

        if ($track->replaygainGain === null) {
            $this->queue->push(EncodeTrack::class, ['track' => $id]);
        }
    }
}
