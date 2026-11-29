<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Webhooks;

use Modules\WhatsApp\Domain\Provider;

/** The System Lab's deliveries (ADR 0014): signed with the number's shared secret, like 360dialog. */
final class LabWebhook extends SharedSecretWebhook
{
    public function provider(): Provider
    {
        return Provider::Lab;
    }
}
