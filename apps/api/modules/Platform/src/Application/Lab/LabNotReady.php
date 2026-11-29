<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use RuntimeException;

/** A scenario that needs something first (e.g. "the last message" when nothing was sent yet). */
final class LabNotReady extends RuntimeException {}
