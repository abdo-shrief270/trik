<?php

declare(strict_types=1);

namespace Modules\Channels\Domain\Meta;

/**
 * The customer read (or received) what the business sent: every outbound message up to `watermark` (Messenger), or
 * the message `mid` (Instagram).
 */
final readonly class Receipt
{
    public function __construct(
        public string $customerId,
        public string $kind,
        public ?int $watermark,
        public ?string $mid,
    ) {}
}
