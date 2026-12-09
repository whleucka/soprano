<?php

declare(strict_types=1);

namespace App\Library;

use getID3;
use getid3_lib;

/**
 * Reads one audio file's tags through getID3 and settles them into Tags.
 *
 * Each fallback answers a real rip, and they are Echo's, which the album
 * hashes depend on (Identity): no album artist means the artist; a compilation flag (iTunes TCMP, MP4 cpil,
 * Vorbis COMPILATION) or any "VA" spelling means Various Artists; no title
 * means the file name. Unknown genre and year are null, and the view says
 * "Unknown".
 */
final class TagReader
{
    public const UNKNOWN_ARTIST = 'Unknown Artist';
    public const UNKNOWN_ALBUM = 'Unknown Album';

    private readonly getID3 $getId3;

    public function __construct()
    {
        $this->getId3 = new getID3();
        $this->getId3->option_md5_data = false;
        $this->getId3->option_md5_data_source = false;
        $this->getId3->option_sha1_data = false;
        $this->getId3->encoding = 'UTF-8';
    }

    /** Null when getID3 cannot make sense of the file at all. */
    public function read(string $path): ?Tags
    {
        try {
            $info = $this->getId3->analyze($path);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($info) || isset($info['error'])) {
            return null;
        }

        getid3_lib::CopyTagsToComments($info);

        return $this->settle($info, $path);
    }

    /** @param array<string, mixed> $info */
    private function settle(array $info, string $path): Tags
    {
        $tag = static function (string $key) use ($info): string {
            $value = $info['comments'][$key][0] ?? '';

            return is_scalar($value) ? trim((string) $value) : '';
        };

        $albumArtist = $tag('band') !== '' ? $tag('band') : $tag('albumartist');
        $artist = $tag('artist') !== '' ? $tag('artist') : $albumArtist;

        if ($tag('part_of_a_compilation') === '1' || $tag('compilation') === '1') {
            $albumArtist = Identity::VARIOUS_ARTISTS;
        }

        if ($albumArtist === '') {
            $albumArtist = $artist !== '' ? $artist : self::UNKNOWN_ARTIST;
        }

        if (Identity::isVariousArtists($albumArtist)) {
            $albumArtist = Identity::VARIOUS_ARTISTS;
        }

        if (Identity::isVariousArtists($artist)) {
            $artist = Identity::VARIOUS_ARTISTS;
        }

        if ($artist === '') {
            $artist = $albumArtist;
        }

        $seconds = $info['playtime_seconds'] ?? null;
        $bitrate = $info['bitrate'] ?? null;

        return new Tags(
            artist: $artist,
            albumArtist: $albumArtist,
            album: $tag('album') !== '' ? $tag('album') : self::UNKNOWN_ALBUM,
            title: $tag('title') !== '' ? $tag('title') : pathinfo($path, PATHINFO_FILENAME),
            trackNumber: self::leadingNumber($tag('track_number')),
            discNumber: self::leadingNumber($tag('part_of_a_set')),
            genre: $tag('genre') !== '' ? $tag('genre') : null,
            // Stored from YEAR, or DATE when there is none (Vorbis files carry
            // only DATE). Hashed from YEAR alone, as Echo hashed it, so a FLAC
            // album keeps the hash Echo gave it while gaining a year.
            year: self::year($tag('year')) ?? self::year($tag('date')),
            albumYearTag: $tag('year'),
            lengthMs: is_numeric($seconds) ? (int) round((float) $seconds * 1000) : null,
            bitrate: is_numeric($bitrate) ? (int) round((float) $bitrate) : null,
            mimeType: is_string($info['mime_type'] ?? null) ? $info['mime_type'] : 'application/octet-stream',
            trackGain: self::gain($info, 'track', 'adjustment') ?? $this->gainTag($info, 'replaygain_track_gain'),
            trackPeak: self::gain($info, 'track', 'peak') ?? $this->gainTag($info, 'replaygain_track_peak'),
            albumGain: self::gain($info, 'album', 'adjustment') ?? $this->gainTag($info, 'replaygain_album_gain'),
            albumPeak: self::gain($info, 'album', 'peak') ?? $this->gainTag($info, 'replaygain_album_peak'),
            artistMbid: $this->mbid($info, 'musicbrainz_artistid', 'MusicBrainz Artist Id'),
            albumMbid: $this->mbid($info, 'musicbrainz_albumid', 'MusicBrainz Album Id'),
            cover: self::embeddedCover($info),
            lyrics: $tag('unsynchronised_lyric') !== '' ? $tag('unsynchronised_lyric') : null,
        );
    }

    /** "03/12" is 3, "1-2" is 1: the number before any separator. */
    private static function leadingNumber(string $value): ?int
    {
        return preg_match('/^\s*(\d{1,4})/', $value, $m) === 1 && (int) $m[1] > 0 ? (int) $m[1] : null;
    }

    /** "1997", "1997-05-12" and "1997/05" are all 1997. */
    private static function year(string $value): ?int
    {
        return preg_match('/^\s*(\d{4})/', $value, $m) === 1 && (int) $m[1] > 0 ? (int) $m[1] : null;
    }

    /** @param array<string, mixed> $info */
    private static function gain(array $info, string $scope, string $key): ?float
    {
        $value = $info['replay_gain'][$scope][$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * ReplayGain written as text: a Vorbis comment, or the TXXX frame that
     * foobar2000 and beets write into MP3s, which getID3 does not parse into
     * replay_gain. "-6.25 dB" is -6.25.
     *
     * @param array<string, mixed> $info
     */
    private function gainTag(array $info, string $name): ?float
    {
        $value = $info['comments'][$name][0] ?? null;

        if (!is_scalar($value)) {
            $frames = $info['id3v2']['TXXX'] ?? [];

            foreach (is_array($frames) ? $frames : [] as $frame) {
                if (is_array($frame) && strcasecmp((string) ($frame['description'] ?? ''), $name) === 0) {
                    $value = $frame['data'] ?? null;
                    break;
                }
            }
        }

        return is_scalar($value) && preg_match('/^\s*([-+]?\d+(?:\.\d+)?)/', (string) $value, $m) === 1 ? (float) $m[1] : null;
    }

    /** @param array<string, mixed> $info */
    private static function embeddedCover(array $info): ?string
    {
        $data = $info['comments']['picture'][0]['data']
            ?? $info['id3v2']['APIC'][0]['data']
            ?? $info['id3v2']['PIC'][0]['data']
            ?? null;

        return is_string($data) && $data !== '' ? $data : null;
    }

    /** @param array<string, mixed> $info */
    private function mbid(array $info, string $vorbisKey, string $txxxDescription): string
    {
        if (isset($info['comments'][$vorbisKey][0]) && is_scalar($info['comments'][$vorbisKey][0])) {
            return self::cleanMbid((string) $info['comments'][$vorbisKey][0]);
        }

        $frames = $info['id3v2']['TXXX'] ?? [];

        foreach (is_array($frames) ? $frames : [] as $frame) {
            if (is_array($frame) && strcasecmp((string) ($frame['description'] ?? ''), $txxxDescription) === 0) {
                return self::cleanMbid((string) ($frame['data'] ?? ''));
            }
        }

        return '';
    }

    /**
     * Some taggers write the TXXX MusicBrainz frames as UTF-16, and getID3
     * leaves the raw bytes (a BOM, then interleaved nulls). An id is a UUID,
     * or several joined by "/" for a multi-artist track; anything else is
     * dropped rather than stored.
     */
    private static function cleanMbid(string $value): string
    {
        $value = preg_replace('/^(\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)/', '', $value) ?? $value;

        if (str_contains($value, "\0")) {
            $decoded = @mb_convert_encoding($value, 'UTF-8', 'UTF-16LE,UTF-16BE');
            $value = is_string($decoded) && $decoded !== '' ? $decoded : str_replace("\0", '', $value);
        }

        $value = trim($value);

        return preg_match('~^[0-9a-f\-/]+$~i', $value) === 1 ? $value : '';
    }
}
