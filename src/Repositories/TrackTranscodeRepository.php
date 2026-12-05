<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Library\Loudness;
use Hydra\Database\Contracts\ConnectionInterface;

/**
 * The track_transcodes table: what each Opus encode was made from, so an
 * encode is stale exactly when the source file or the gain it should carry
 * has moved on since.
 */
final class TrackTranscodeRepository
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * What an encode of the track would be made from now. Null for a track
     * that is not there.
     *
     * @return array{hash: string, path: string, mtime: int, gain: ?float}|null
     */
    public function source(int $trackId): ?array
    {
        $row = $this->db->selectOne(
            'SELECT t.hash, t.path, t.file_mtime, t.replaygain_gain, f.avg_loudness_db
             FROM tracks t LEFT JOIN track_features f ON f.track_id = t.id
             WHERE t.id = ?',
            [$trackId],
        );

        return $row === null ? null : [
            'hash' => (string) $row['hash'],
            'path' => (string) $row['path'],
            'mtime' => (int) $row['file_mtime'],
            'gain' => self::gain($row),
        ];
    }

    /** @return array{needed: bool, mtime: int, gain: ?float, bytes: ?int}|null null when never looked at */
    public function find(int $trackId): ?array
    {
        $row = $this->db->selectOne('SELECT needed, source_mtime, gain_db, bytes FROM track_transcodes WHERE track_id = ?', [$trackId]);

        return $row === null ? null : [
            'needed' => (bool) $row['needed'],
            'mtime' => (int) $row['source_mtime'],
            'gain' => $row['gain_db'] === null ? null : (float) $row['gain_db'],
            'bytes' => $row['bytes'] === null ? null : (int) $row['bytes'],
        ];
    }

    /**
     * No portable upsert (SPEC §7): a second record for the same track, from
     * two encodes at once, updates the first.
     */
    public function record(int $trackId, bool $needed, int $mtime, ?float $gain, ?int $bytes): void
    {
        $values = [(int) $needed, $mtime, $gain, $bytes];

        if ($this->find($trackId) === null) {
            $this->db->execute(
                'INSERT INTO track_transcodes (track_id, needed, source_mtime, gain_db, bytes) VALUES (?, ?, ?, ?, ?)',
                [$trackId, ...$values],
            );

            return;
        }

        $this->db->execute(
            'UPDATE track_transcodes SET needed = ?, source_mtime = ?, gain_db = ?, bytes = ?, encoded_at = CURRENT_TIMESTAMP WHERE track_id = ?',
            [...$values, $trackId],
        );
    }

    /**
     * Tracks whose encode is missing or stale: never looked at, a source
     * changed since, or (for those that are encoded) a gain that differs from
     * the one baked in, typically Essentia's loudness arriving after the
     * encode. Echo needed a separate nightly "regain" job for that case.
     *
     * @return list<int>
     */
    public function due(int $limit): array
    {
        $rows = $this->db->select(
            'SELECT t.id, t.file_mtime, t.replaygain_gain, f.avg_loudness_db, x.needed, x.source_mtime, x.gain_db
             FROM tracks t
             LEFT JOIN track_features f ON f.track_id = t.id
             LEFT JOIN track_transcodes x ON x.track_id = t.id
             WHERE x.track_id IS NULL OR x.source_mtime <> t.file_mtime OR x.needed = 1
             ORDER BY t.id',
        );
        $due = [];

        foreach ($rows as $row) {
            if (count($due) >= $limit) {
                break;
            }

            $fresh = $row['needed'] !== null
                && (int) $row['source_mtime'] === (int) $row['file_mtime']
                && (!(bool) $row['needed'] || self::sameGain($row['gain_db'] === null ? null : (float) $row['gain_db'], self::gain($row)));

            if (!$fresh) {
                $due[] = (int) $row['id'];
            }
        }

        return $due;
    }

    public static function sameGain(?float $a, ?float $b): bool
    {
        return $a === null || $b === null ? $a === $b : abs($a - $b) < 0.005;
    }

    /** @param array<string, mixed> $row */
    private static function gain(array $row): ?float
    {
        return Loudness::gainDb(
            $row['replaygain_gain'] === null ? null : (float) $row['replaygain_gain'],
            $row['avg_loudness_db'] === null ? null : (float) $row['avg_loudness_db'],
        );
    }
}
