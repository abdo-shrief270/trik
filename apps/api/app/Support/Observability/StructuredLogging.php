<?php

declare(strict_types=1);

namespace App\Support\Observability;

use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Logger as Monolog;

/**
 * The `tap` of Trik's log channels (config/logging.php, #31): correlation ids on every record, personal data and
 * secrets masked (observability.logs.redact), and one JSON object per line when observability.logs.format is `json`.
 */
final class StructuredLogging
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (! $monolog instanceof Monolog) {
            return;
        }

        // Monolog runs the last pushed first (and Laravel's Context processor, pushed after this tap, before both):
        // Context, then the correlation ids, then the redaction over all of it
        if ((bool) config('observability.logs.redact', true)) {
            $monolog->pushProcessor(new RedactSensitiveData);
        }
        $monolog->pushProcessor(new AddCorrelationIds);

        if (config('observability.logs.format') === 'json') {
            foreach ($monolog->getHandlers() as $handler) {
                if ($handler instanceof FormattableHandlerInterface) {
                    $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, true, true, true);
                    $handler->setFormatter($formatter);
                }
            }
        }
    }
}
