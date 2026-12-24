<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Carbon\CarbonInterface;
use SensitiveParameter;

/** A seller's own Meta app as it is saved with a number, once Meta agreed to all of it (OwnMetaApp). */
final readonly class OwnAppDetails
{
    public function __construct(
        public string $appId,
        #[SensitiveParameter] public string $appSecret,
        public ?CarbonInterface $tokenExpiresAt = null,
    ) {}
}
