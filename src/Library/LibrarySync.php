<?php

declare(strict_types=1);

namespace App\Library;

use App\Config\LibraryConfig;
use App\Entities\Album;
use App\Entities\Artist;
use App\Entities\Track;
use App\Repositories\AlbumRepository;
use App\Repositories\ArtistRepository;
use App\Repositories\TrackRepository;
use FilesystemIterator;
use Generator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Brings the database in line with the files under the library root.
 *
 * A new file is read and added. A known file whose size or modification time
 * changed is read again and its row rewritten in place, keeping its id, so a
 * retag never costs anyone their plays, likes or playlists (Echo needed a
 * separate refresh command for that). A known file that did not change is not
 * opened. A row whose file is gone is deleted, and then any album and artist
 * left with nothing.
 *
 * The scan never deletes on an empty or missing root: an unmounted library
 * looks exactly like a library someone deleted, and only one of those is true.
 */
final class LibrarySync
{
    private const EXTENSIONS = ['mp3', 'flac', 'ogg', 'oga', 'opus', 'm4a', 'aac', 'wav', 'wma', 'webm'];

    /**
     * Some download and copy tools leave a second copy beside the original,
     * named with a .NET DateTime.Ticks suffix ("London_639164743125524231.flac").
     */
    private const DUPLICATE_SUFFIX = '/_\d{15,}$/';

    /** @var array<string, int> hash => id, for this run */
    private array $artists = [];

    /** @var array<string, int> hash => id, for this run */
    private array $albums = [];

    /** @var array<int, true> albums with no cover yet, for this run */
    private array $coverless = [];

    public function __construct(
        private readonly LibraryConfig $config,
        private readonly TagReader $reader,
        private readonly CoverArt $covers,
        private readonly ArtistRepository $artistRows,
        private readonly AlbumRepository $albumRows,
        private readonly TrackRepository $trackRows,
        private readonly LoggerInterface $log,
        private readonly EventDispatcherInterface $events,
    ) {}

    public function sync(): SyncResult
    {
        $root = $this->config->path;

        if (!is_dir($root)) {
            return new SyncResult(error: "The library root {$root} is not a directory. In Docker, set MUSIC_DIR in .env; outside it, set LIBRARY_PATH.");
        }

        $this->artists = $this->albums = $this->coverless = [];
        $index = $this->trackRows->index();
        $seen = $addedIds = [];
        $scanned = $added = $updated = $unchanged = $failed = 0;

        foreach ($this->files($root) as $file) {
            $scanned++;
            $path = substr($file->getPathname(), strlen($root) + 1);
            $hash = Identity::track($path);
            $seen[$hash] = true;
            $size = (int) $file->getSize();
            $mtime = (int) $file->getMTime();
            $known = $index[$hash] ?? null;

            if ($known !== null && $known['size'] === $size && $known['mtime'] === $mtime) {
                $unchanged++;

                continue;
            }

            try {
                $track = $this->read($file->getPathname(), $path, $hash, $size, $mtime);

                if ($known === null) {
                    $addedIds[] = $this->trackRows->create($track);
                    $added++;
                } else {
                    $this->trackRows->update($known['id'], $track);
                    $updated++;
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->log->warning('Library sync could not read {path}: {error}', ['path' => $path, 'error' => $e->getMessage()]);
            }
        }

        $removed = 0;

        if ($scanned > 0) {
            $removed = $this->trackRows->deleteByHashes(array_keys(array_diff_key($index, $seen)));
        }

        if ($removed > 0 || $updated > 0) {
            $this->prune();
        }

        if ($addedIds !== []) {
            $this->events->dispatch(new TracksAdded($addedIds));
        }

        return new SyncResult($scanned, $added, $updated, $unchanged, $removed, $failed);
    }

    /**
     * Reads covers again without scanning the library: for the albums that
     * have none, or with $all for every album (after changing how covers are
     * chosen). A replaced cover's old file is deleted.
     *
     * @return array{checked: int, updated: int}
     */
    public function covers(bool $all = false): array
    {
        $checked = $updated = 0;

        foreach ($this->albumRows->covers(!$all) as $album) {
            $checked++;
            $cover = null;

            // Embedded art can be on any track, so each is tried in playing
            // order until one has a cover; the folder is looked at each time.
            foreach ($this->trackRows->pathsOfAlbum($album['id']) as $path) {
                $absolute = $this->config->path . '/' . $path;
                $cover = $this->covers->store($this->reader->read($absolute)?->cover, dirname($absolute));

                if ($cover !== null) {
                    break;
                }
            }

            if ($cover === null) {
                continue;
            }

            $this->albumRows->setCover($album['id'], $cover['key'], $cover['color']);
            $updated++;

            if ($album['cover'] !== null) {
                $this->covers->forget($album['cover']);
            }
        }

        return ['checked' => $checked, 'updated' => $updated];
    }

    private function read(string $absolute, string $path, string $hash, int $size, int $mtime): Track
    {
        $tags = $this->reader->read($absolute) ?? throw new \RuntimeException('getID3 could not analyse the file');

        // The MusicBrainz artist id in the tags is the performer's. The album
        // artist shares it only when they are the same name, which is every
        // album but a compilation.
        $performer = $this->artist($tags->artist, $tags->artistMbid);
        $albumArtist = $tags->albumArtist === $tags->artist ? $performer : $this->artist($tags->albumArtist, '');

        return new Track(
            hash: $hash,
            albumId: $this->album($albumArtist, $tags, dirname($absolute)),
            artistId: $performer,
            path: $path,
            fileSize: $size,
            fileMtime: $mtime,
            mimeType: $tags->mimeType,
            title: $tags->title,
            discNumber: $tags->discNumber,
            trackNumber: $tags->trackNumber,
            lengthMs: $tags->lengthMs,
            bitrate: $tags->bitrate,
            genre: $tags->genre,
            year: $tags->year,
            replaygainGain: $tags->trackGain,
            replaygainPeak: $tags->trackPeak,
        );
    }

    private function artist(string $name, string $mbid): int
    {
        $hash = Identity::artist($name);

        return $this->artists[$hash] ??= $this->artistRows->findByHash($hash)->id
            ?? $this->artistRows->create(new Artist($hash, $name, MusicBrainz::mbid($mbid) ?: null, null, null));
    }

    /**
     * The first track of an album to be added decides its genre and year. Its
     * cover is the first one any of its tracks offers: files are walked in
     * whatever order the filesystem keeps, so the first track seen may well
     * be one without embedded art.
     */
    private function album(int $artistId, Tags $tags, string $directory): int
    {
        $hash = Identity::album($tags->albumArtist, $tags->album, $tags->albumYearTag, $tags->albumMbid);

        if (!isset($this->albums[$hash])) {
            $existing = $this->albumRows->findByHash($hash);

            if ($existing !== null && $existing->id !== null) {
                $this->albums[$hash] = $existing->id;

                if ($existing->cover === null) {
                    $this->coverless[$existing->id] = true;
                }
            }
        }

        if (isset($this->albums[$hash])) {
            $id = $this->albums[$hash];

            if (isset($this->coverless[$id]) && $tags->cover !== null) {
                $cover = $this->covers->store($tags->cover, $directory);

                if ($cover !== null) {
                    $this->albumRows->setCover($id, $cover['key'], $cover['color']);
                    unset($this->coverless[$id]);
                }
            }

            return $id;
        }

        $cover = $this->covers->store($tags->cover, $directory);

        $id = $this->albums[$hash] = $this->albumRows->create(new Album(
            hash: $hash,
            artistId: $artistId,
            title: $tags->album,
            year: $tags->year,
            genre: $tags->genre,
            cover: $cover['key'] ?? null,
            dominantColor: $cover['color'] ?? null,
            replaygainGain: $tags->albumGain,
            replaygainPeak: $tags->albumPeak,
            // The first id alone: a tag may join several with "/", and the
            // column holds one. The hash above takes the tag as it is, as Echo's did.
            musicbrainzId: MusicBrainz::mbid($tags->albumMbid) ?: null,
        ));

        if ($cover === null) {
            $this->coverless[$id] = true;
        }

        return $id;
    }

    private function prune(): void
    {
        foreach ($this->albumRows->pruneEmpty() as $cover) {
            $this->covers->forget($cover);
        }

        $this->artistRows->pruneUnused();
        $this->artists = $this->albums = $this->coverless = [];
    }

    /** @return Generator<SplFileInfo> */
    private function files(string $root): Generator
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if (!$file->isFile() || !in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)) {
                continue;
            }

            if (preg_match(self::DUPLICATE_SUFFIX, pathinfo($file->getFilename(), PATHINFO_FILENAME)) === 1) {
                continue;
            }

            yield $file;
        }
    }
}
