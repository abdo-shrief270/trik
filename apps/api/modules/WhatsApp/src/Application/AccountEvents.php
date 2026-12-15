<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Modules\WhatsApp\Domain\Inbound\NumberHealthUpdate;
use Modules\WhatsApp\Domain\Inbound\TemplateStatusUpdate;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Account-level webhooks (#52, #54), inside the workspace's webhook batch: template statuses go to the template
 * manager; quality, account and name updates go to the number they name (by display phone number) among the WABA's
 * numbers here, or to all of them when none is named. Rare (a few a day per WABA): one small query each.
 */
final class AccountEvents
{
    public function __construct(private readonly TemplateManager $templates, private readonly NumberHealth $health) {}

    /** @param list<array{0: string, 1: TemplateStatusUpdate|NumberHealthUpdate}> $items number id (where it was delivered) and the event */
    public function apply(array $items): void
    {
        foreach ($items as [$numberId, $item]) {
            if ($item instanceof TemplateStatusUpdate) {
                $this->templates->applyStatus($numberId, $item);

                continue;
            }
            $delivered = WhatsAppNumber::query()->find($numberId);
            if ($delivered === null) {
                continue;
            }
            $numbers = $delivered->waba_id === null ? collect([$delivered])
                : WhatsAppNumber::query()->where('provider', $delivered->provider)->where('waba_id', $delivered->waba_id)->where('status', 'active')->get();
            $digits = $item->displayPhoneNumber !== null ? $this->digits($item->displayPhoneNumber) : null;
            foreach ($numbers as $number) {
                if ($digits === null || $this->digits((string) $number->display_phone_number) === $digits) {
                    $this->health->fromWebhook($number, $item);
                }
            }
        }
    }

    private function digits(string $phone): string
    {
        try {
            return PhoneNumber::fromString($phone)->digits;
        } catch (\Throwable) {
            return (string) preg_replace('/\D+/', '', $phone);
        }
    }
}
