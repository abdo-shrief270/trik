<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StorePages;

use DateTimeInterface;
use Modules\Orders\Application\OrderScope;

/** What the store pages show and need of the calling store. */
final readonly class ConnectedStore
{
    /**
     * @param  string|null  $feature  the connector's own feature flag, on top of `commerce`
     * @param  string|null  $tagSetting  the setting that marks an order in the store when it is confirmed, where the platform has one
     * @param  string|null  $cancelSetting  the setting that cancels it in the store, where that is a switch of its own
     * @param  array<string, bool>  $settings
     */
    public function __construct(
        public string $id,
        public string $platform,
        public ?string $feature,
        public ?string $name,
        public string $status,
        public ?DateTimeInterface $lastEventAt,
        public ?string $lastError,
        public ?string $tagSetting,
        public ?string $cancelSetting,
        public array $settings,
        public ?string $testedAt,
        public OrderScope $orders,
    ) {}
}
