<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use Modules\Addresses\Domain\Currency;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Payments\Infrastructure\Models\PaymentLink;
use Modules\Payments\Infrastructure\Models\PaymentsSettings;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Throwable;

/**
 * Sends a payment link to the customer in chat (#215, #189): a free-form message, so only inside the 24-hour window and
 * from the number they wrote to (right after a Confirm tap it always is); otherwise nothing goes out and the agent
 * shares the link. The message links to Trik's own page, or the gateway's when the page can't show it (PaymentPage::url). System Lab numbers stay behind the lab fence (SendMessage).
 */
final class LinkMessages
{
    public function __construct(
        private readonly ConversationReader $conversations,
        private readonly NumberDirectory $numbers,
        private readonly SendMessage $send,
    ) {}

    /** The message id, or null when it couldn't go out. */
    public function tell(PaymentLink $link, OrderSnapshot $order): ?string
    {
        $window = $this->conversations->windowForContact($order->contactId);
        $numberId = $window['number_id'];
        if (! $window['open'] || $numberId === null || ! $this->numbers->isActive($numberId) || $link->url === null) {
            return null;
        }
        try {
            return $this->send->fromNumber($numberId, PhoneNumber::fromString($order->customerPhone), new TextMessage(self::text($link, $order)))->id;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function text(PaymentLink $link, OrderSnapshot $order): string
    {
        $language = PaymentsSettings::current()->language === 'en' ? 'en' : 'ar';
        $key = $link->purpose === 'prepaid' && $link->discount > 0 ? 'payments::links.prepaid' : 'payments::links.order';

        return trans($key, [
            'number' => $order->number,
            'amount' => self::money($link->amount, $link->currency),
            'saved' => self::money($link->discount, $link->currency),
            'url' => PaymentPage::url($link) ?? (string) $link->url,
            'hours' => (int) round(max(1, $link->expires_at->diffInHours(now(), true))),
        ], $language);
    }

    private static function money(int $minor, string $currency): string
    {
        return Currency::major($minor, $currency).' '.($currency === 'EGP' ? 'ج.م' : $currency);
    }
}
