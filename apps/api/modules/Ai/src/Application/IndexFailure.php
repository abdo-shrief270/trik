<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use RuntimeException;

/** Why a source could not be indexed; the message is the stable code stored on the source. */
final class IndexFailure extends RuntimeException {}
