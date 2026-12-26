<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Modules\Ai\Application\AiClient;
use Modules\Channels\Application\MetaClients;
use Modules\Commerce\Application\Sheets\SheetsInstall;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Couriers\Application\CourierProviders;
use Modules\Media\Application\Scanning;
use Modules\Payments\Application\PaymentGateways;
use Modules\WhatsApp\Application\OnboardNumber;

/**
 * What this server is connected to, from its own configuration: yes or no, never a value, a name or an address. HQ's "Not
 * possible yet" is the ones that say no, so the list is true by itself. Each module answers for its own; the stand-ins of
 * development (the fake courier, the fake gateway…) never count. Nothing is called.
 */
final class ServerConnections
{
    /** In the order HQ lists them. */
    public const array ALL = ['whatsapp_onboarding', 'shopify', 'payments', 'couriers', 'google_sheets', 'social', 'media_scanner', 'ai'];

    public function __construct(
        private readonly OnboardNumber $onboarding,
        private readonly PaymentGateways $gateways,
        private readonly CourierProviders $couriers,
        private readonly SheetsInstall $sheets,
    ) {}

    /** @return list<array{id: string, ready: bool}> */
    public function list(): array
    {
        return array_map(fn (string $id): array => ['id' => $id, 'ready' => $this->ready($id)], self::ALL);
    }

    private function ready(string $id): bool
    {
        return match ($id) {
            'whatsapp_onboarding' => $this->onboarding->ready(),
            'shopify' => ShopifyInstall::ready(),
            'payments' => $this->gateways->ready(),
            'couriers' => $this->couriers->ready(),
            'google_sheets' => $this->sheets->ready(),
            'social' => MetaClients::ready(),
            'media_scanner' => Scanning::ready(),
            'ai' => AiClient::ready(),
            default => false,
        };
    }
}
