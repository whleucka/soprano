<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

/** How a dry run leaves its transaction: everything written is undone. */
final class RolledBack extends RuntimeException {}
