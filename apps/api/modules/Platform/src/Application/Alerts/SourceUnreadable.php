<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use RuntimeException;

/**
 * A source that answered, but with nothing to judge by (Redis without `maxmemory`, a missing status file). Its message
 * is safe to log and to show in HQ: a short reason, never a secret, a path or a customer's data.
 */
final class SourceUnreadable extends RuntimeException {}
