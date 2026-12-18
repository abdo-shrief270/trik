<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Contracts;

/** What a source needs to read an account: its id on the platform, its currency and its token (decrypted, in memory only). */
final readonly class AdAccountRef
{
    public function __construct(
        public string $externalId,
        public string $currency,
        #[\SensitiveParameter]
        public string $accessToken,
    ) {}
}
