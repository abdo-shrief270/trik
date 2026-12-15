<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Domain;

/**
 * Meta's list rates in USD per delivered message, in millionths of a dollar (0.0036 USD = 3600), as seeded into
 * `message_costs_rates`. Later cards are added with `php artisan message-costs:rate`, never by editing this one.
 *
 * Source: Meta, "Pricing on the WhatsApp Business Platform" (developers.facebook.com/docs/whatsapp/pricing), the USD list
 * rate card effective 2026-10-01 (per-message pricing; service messages charged beyond 1,000 free a number a month
 * since that date). Cross-checked against resellers' published copies of that card (one lists Meta's rates plus 15%).
 * TO CONFIRM against Meta's CSV before relying on the amounts (docs/releases).
 */
final class RateCard
{
    public const string EFFECTIVE_FROM = '2026-10-01';

    public const string SOURCE = 'Meta USD list rates effective 2026-10-01 (to confirm)';

    /** @var array<string, array<string, int>> market => category => micros */
    public const array RATES = [
        'egypt' => ['marketing' => 64400, 'utility' => 3600, 'authentication' => 3600, 'service' => 3600],
        'saudi_arabia' => ['marketing' => 57600, 'utility' => 10700, 'authentication' => 10700, 'service' => 10700],
        'uae' => ['marketing' => 57600, 'utility' => 15700, 'authentication' => 15700, 'service' => 15700],
        'rest_of_middle_east' => ['marketing' => 39200, 'utility' => 9100, 'authentication' => 9100, 'service' => 9100],
        'other' => ['marketing' => 60400, 'utility' => 7700, 'authentication' => 7700, 'service' => 7700],
    ];
}
