<?php

declare(strict_types=1);

namespace App\Library;

use App\Config\TranscodeConfig;

/**
 * ffmpeg and ffprobe, for the Opus cache: which sources need an encode, and
 * making one.
 *
 * Lossless sources stream badly in browsers (Chrome and Safari stall on large
 * FLACs over HTTP), so each is encoded to Opus once and the encode served in
 * its place. Already-compressed files stream as they are: a second lossy
 * generation buys nothing.
 */
final class Transcoder
{
    /** Lossless by extension alone. */
    private const LOSSLESS = ['flac', 'wav', 'aiff', 'aif', 'ape', 'wv'];

    /** MP4 containers hold AAC (leave it) or ALAC (encode it); only the codec says which. */
    private const PROBED = ['m4a', 'mp4', 'm4b', 'mov'];
    private const LOSSLESS_CODECS = ['alac', 'flac', 'pcm_s16le', 'pcm_s24le', 'pcm_s32le', 'pcm_f32le'];

    /** Below this a gain is inaudible, and not worth a filter. */
    private const MIN_GAIN_DB = 0.05;

    public function __construct(
        private readonly TranscodeConfig $config,
        private readonly string $ffmpeg = 'ffmpeg',
        private readonly string $ffprobe = 'ffprobe',
    ) {}

    public function needed(string $source): bool
    {
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));

        if (in_array($extension, self::LOSSLESS, true)) {
            return true;
        }

        return in_array($extension, self::PROBED, true) && in_array($this->codec($source), self::LOSSLESS_CODECS, true);
    }

    /** Where a track's encode lives, whether or not it has been made. */
    public function file(string $hash): string
    {
        return "{$this->config->path}/{$hash}.opus";
    }

    /**
     * Encodes the source with the gain baked in, and returns the encode's
     * size. Written beside the cache file and renamed over it, so a
     * half-written file is never served, and two encodes of the same track at
     * once each finish whole.
     *
     * @throws TranscodeFailed
     */
    public function encode(string $source, string $hash, ?float $gainDb): int
    {
        if (!is_dir($this->config->path) && !@mkdir($this->config->path, 0775, true) && !is_dir($this->config->path)) {
            throw new TranscodeFailed("Could not create the transcode cache {$this->config->path}. Check that the directory above it is writable by PHP, or set TRANSCODE_PATH.");
        }

        $dest = $this->file($hash);
        $tmp = $dest . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $filter = $gainDb !== null && abs($gainDb) >= self::MIN_GAIN_DB
            ? '-af ' . escapeshellarg(sprintf('volume=%.2fdB', $gainDb)) . ' '
            : '';

        // 48 kHz stereo is Opus's own domain. Surround or high-rate sources
        // (5.1 at 96 kHz) otherwise make libopus fail with -22 and write
        // nothing, and browsers play stereo anyway.
        $command = sprintf(
            '%s -nostdin -y -hide_banner -loglevel error -i %s -vn -map_metadata 0 -ac 2 -ar 48000 %s-c:a libopus -b:a %s -vbr on -f opus %s 2>&1',
            escapeshellarg($this->ffmpeg),
            escapeshellarg($source),
            $filter,
            escapeshellarg($this->config->bitrate),
            escapeshellarg($tmp),
        );

        @set_time_limit(0);
        exec($command, $output, $status);
        $bytes = is_file($tmp) ? (int) filesize($tmp) : 0;

        if ($status !== 0 || $bytes === 0 || !@rename($tmp, $dest)) {
            @unlink($tmp);

            throw new TranscodeFailed(sprintf('ffmpeg could not encode %s (exit %d): %s', basename($source), $status, implode(' ', array_slice($output, -3))));
        }

        return $bytes;
    }

    public function forget(string $hash): void
    {
        @unlink($this->file($hash));
    }

    /** @return list<string> the hashes with an encode in the cache */
    public function cached(): array
    {
        return array_map(
            static fn (string $file): string => basename($file, '.opus'),
            glob("{$this->config->path}/*.opus") ?: [],
        );
    }

    private function codec(string $source): string
    {
        $command = sprintf(
            '%s -v error -select_streams a:0 -show_entries stream=codec_name -of default=nokey=1:noprint_wrappers=1 %s 2>/dev/null',
            escapeshellarg($this->ffprobe),
            escapeshellarg($source),
        );

        return strtolower(trim((string) shell_exec($command)));
    }
}
