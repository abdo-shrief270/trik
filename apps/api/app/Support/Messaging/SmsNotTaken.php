<?php

declare(strict_types=1);

namespace App\Support\Messaging;

use RuntimeException;

/** The SMS gateway certainly didn't take the message (it refused it, or was never reached): sending it again can't make it arrive twice. */
final class SmsNotTaken extends RuntimeException {}
