<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Exceptions;

use RuntimeException;

/** This worker lost its connection to the database and with it the number (NumberLock): its batch must not be stored. */
final class NumberTaken extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The number is no longer held by this worker: nothing of the batch is stored.');
    }
}
