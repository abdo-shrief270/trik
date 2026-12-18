<?php

declare(strict_types=1);

namespace Modules\Media\Application\Exceptions;

use RuntimeException;

/** The scanner gave no verdict: the file stays pending and the scan is retried. */
final class ScannerUnavailable extends RuntimeException {}
