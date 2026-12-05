<?php

// Stands in for bin/essentia_extract.py in tests: same protocol, paths on
// stdin and JSON lines out. A path with "undecodable" in it is Essentia's
// per-file error; one with "crash" is the extractor dying.
foreach (file('php://stdin', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $path) {
    if (str_contains($path, 'crash')) {
        fwrite(STDERR, "Traceback: essentia blew up\n");
        exit(3);
    }

    echo json_encode(str_contains($path, 'undecodable')
        ? ['path' => $path, 'error' => 'empty audio stream', 'extractor' => 'fake:1']
        : ['path' => $path, 'bpm' => 128.0, 'danceability' => 1.2, 'energy' => 0.01, 'avg_loudness_db' => -10.0,
            'dyn_complexity' => 3.1, 'key_root' => 'A', 'key_scale' => 'minor', 'key_strength' => 0.8, 'zcr' => 0.05,
            'extractor' => 'fake:1']), "\n";
}
