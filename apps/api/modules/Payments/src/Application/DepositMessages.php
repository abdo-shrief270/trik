<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use Modules\Addresses\Domain\Currency;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Payments\Infrastructure\Models\Deposit;
use Modules\Payments\Infrastructure\Models\PaymentLink;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Throwable;

/**
 * Tells the customer about their deposit in chat: the link, or the seller's transfer instructions, with what is left to
 * pay on delivery. A free-form message, so only inside the 24-hour window and from the number they wrote to (right
 * after a Confirm tap it always is); otherwise nothing goes out and the agent shares it.
 */
final class DepositMessages
{
    public function __construct(
        private readonly ConversationReader $conversations,
        private readonly NumberDirectory $numbers,
        private readonly SendMessage $send,
    ) {}

    /** @return array{result: 'sent'|'skipped', message_id: string|null} */
    public function tell(Deposit $deposit, OrderSnapshot $order, bool $reminder = false): array
    {
        $window = $this->conversations->windowForContact($order->contactId);
        $numberId = $window['number_id'];
        if (! $window['open'] || $numberId === null || ! $this->numbers->isActive($numberId)) {
            return ['result' => 'skipped', 'message_id' => null];
        }

        $text = self::text($deposit, $order, $reminder);
        try {
            $message = $this->send->fromNumber($numberId, PhoneNumber::fromString($order->customerPhone), new TextMessage($text));
        } catch (Throwable $e) {
            report($e);

            return ['result' => 'skipped', 'message_id' => null];
        }

        return ['result' => 'sent', 'message_id' => $message->id];
    }

    public static function text(Deposit $deposit, OrderSnapshot $order, bool $reminder = false): string
    {
        $language = $deposit->language;
        $vars = [
            'number' => $order->number,
            'amount' => self::money($deposit->amount, $deposit->currency),
            'rest' => self::money(max(0, $order->codAmount - $deposit->amount), $deposit->currency),
            'url' => self::pageUrl($deposit) ?? (string) $deposit->link_url,
            'instructions' => trim((string) $deposit->instructions),
        ];
        $body = trans($deposit->method === 'link' ? 'payments::deposit.link' : 'payments::deposit.manual', $vars, $language);

        return $reminder ? trans('payments::deposit.reminder', [], $language).' '.$body : $body;
    }

    /** Trik's own page for the deposit's link; null for a deposit without a payment link (the installation's gateway). */
    private static function pageUrl(Deposit $deposit): ?string
    {
        $link = $deposit->link_id === null ? null : PaymentLink::query()->find($deposit->link_id);

        return $link === null ? null : PaymentPage::url($link);
    }

    private static function money(int $minor, string $currency): string
    {
        return Currency::major($minor, $currency).' '.($currency === 'EGP' ? 'ج.م' : $currency);
    }
}
