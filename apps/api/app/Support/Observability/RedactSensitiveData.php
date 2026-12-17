<?php

declare(strict_types=1);

namespace App\Support\Observability;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/** A Monolog processor: Redactor over each record's message, context (a logged exception's message too) and extra (#31). */
final class RedactSensitiveData implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $context = Redactor::array($record->context);
        foreach ($context as $key => $value) {
            if ($value instanceof Throwable) {
                $context[$key] = Redactor::throwable($value); // an exception's message can quote personal data
            }
        }

        return $record->with(
            message: Redactor::text($record->message),
            context: $context,
            extra: Redactor::array($record->extra),
        );
    }
}
