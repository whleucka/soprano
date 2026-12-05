<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Signal-level audio features from Essentia: tempo, danceability, key,
 * energy, loudness. Runs bin/essentia_extract.py in the Python venv the php
 * image builds, one file per process: loading Essentia costs about a second,
 * against ten or more for the analysis itself, and one process per job keeps
 * a crash to one track.
 */
final class Essentia
{
    public const DEFAULT_PYTHON = '/opt/essentia/bin/python';

    /** @param list<string> $command the extractor, reading paths on stdin and writing JSON lines */
    public function __construct(private readonly array $command) {}

    public static function at(string $python): self
    {
        return new self([$python, dirname(__DIR__, 2) . '/bin/essentia_extract.py']);
    }

    /** False where the venv is missing: outside Docker, and in CI. */
    public function available(): bool
    {
        return isset($this->command[0]) && is_executable($this->command[0]);
    }

    /**
     * The file's features, or ['error' => ...] for a file Essentia could not
     * decode, which is an answer and is recorded. Throws when the extractor
     * itself failed, which is not, so the queue tries again.
     *
     * @return array<string, mixed>
     */
    public function analyze(string $path): array
    {
        if (!$this->available()) {
            throw new \RuntimeException("The Essentia interpreter {$this->command[0]} is not there. Inside Docker the php image builds it; elsewhere set ESSENTIA_PYTHON to a Python with the essentia package.");
        }

        $process = proc_open($this->command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the Essentia extractor: ' . implode(' ', $this->command));
        }

        fwrite($pipes[0], $path . "\n");
        fclose($pipes[0]);
        $line = (string) stream_get_contents($pipes[1]);
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        $data = json_decode(trim($line), true);

        if ($status !== 0 || !is_array($data) || ($data['path'] ?? null) !== $path) {
            throw new \RuntimeException("The Essentia extractor failed (exit {$status})" . ($stderr !== '' ? ': ' . substr($stderr, -300) : ''));
        }

        return $data;
    }
}
