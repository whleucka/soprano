<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Library\Identity;
use App\Library\MusicBrainz;
use App\Library\TagReader;
use App\Library\Wikimedia;
use App\Repositories\ArtistRepository;
use Hydra\Filesystem\Contracts\PublicStorageInterface;
use Hydra\Queue\Contracts\JobInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * A photo of one artist, from keyless public sources only:
 *
 *     MusicBrainz id (from the tags, or a sure search by name)
 *       └─ MusicBrainz URL relations
 *            ├─ Wikidata P18, scaled by Commons      (preferred: curated)
 *            └─ Wikipedia article's lead image       (fallback)
 *
 * Stored on the public disk as it came, once GD can decode it. A miss is
 * recorded and not looked for again unless asked (`--missing`); a failed
 * request throws, and the queue retries it.
 */
final class FindArtistImage implements JobInterface
{
    public const DIRECTORY = 'artists';

    private const NOT_A_PERSON = [Identity::VARIOUS_ARTISTS, TagReader::UNKNOWN_ARTIST];

    public function __construct(
        private readonly ArtistRepository $artists,
        private readonly MusicBrainz $musicBrainz,
        private readonly Wikimedia $wikimedia,
        private readonly PublicStorageInterface $disk,
        private readonly StreamFactoryInterface $streams,
    ) {}

    public function handle(array $payload): void
    {
        $artist = $this->artists->find((int) ($payload['artist'] ?? 0));
        $again = (bool) ($payload['missing'] ?? false);

        if ($artist === null || $artist->id === null || $artist->image !== null || ($artist->imageCheckedAt !== null && !$again)) {
            return;
        }

        if (in_array($artist->name, self::NOT_A_PERSON, true)) {
            $this->artists->recordImage($artist->id, null, null);

            return;
        }

        $mbid = MusicBrainz::mbid($artist->musicbrainzId ?? '');

        if ($mbid === '') {
            $mbid = $this->musicBrainz->searchArtist($artist->name) ?? '';
        }

        $image = $mbid === '' ? null : $this->image($this->musicBrainz->links($mbid));
        $this->artists->recordImage($artist->id, $image, $mbid !== '' ? $mbid : null);
    }

    /** @param array<string, list<string>> $links */
    private function image(array $links): ?string
    {
        $candidates = [
            ...array_map($this->wikimedia->wikidataImage(...), $links['wikidata'] ?? []),
            ...array_map($this->wikimedia->wikipediaImage(...), $links['wikipedia'] ?? []),
        ];

        foreach (array_filter($candidates) as $url) {
            $bytes = $this->wikimedia->download($url);

            if ($bytes !== null && @imagecreatefromstring($bytes) !== false) {
                return $this->disk->put(self::DIRECTORY, $this->streams->createStream($bytes));
            }
        }

        return null;
    }
}
