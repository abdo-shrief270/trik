<?php

declare(strict_types=1);

namespace App\Support\Observability;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/** A Monolog processor: Redactor over each record's message, context (a logged exception's message too) and extra (#31). */
final class RedactSensitiveData implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: Redactor::text($record->message),
            context: Redactor::array($record->context),
            extra: Redactor::array($record->extra),
        );
    }
}
