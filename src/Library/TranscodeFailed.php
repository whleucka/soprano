<?php

declare(strict_types=1);

namespace App\Library;

/** ffmpeg did not produce an encode. Thrown out of the job, so the queue tries again. */
final class TranscodeFailed extends \RuntimeException {}
