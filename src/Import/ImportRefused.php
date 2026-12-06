<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

/** Something has to be done before the import can run; the message says what. Nothing was written. */
final class ImportRefused extends RuntimeException {}
