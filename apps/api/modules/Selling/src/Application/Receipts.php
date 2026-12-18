<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;
use Modules\Selling\Infrastructure\Models\SellingSettings;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The receipt (#217): the order's lines, discount, delivery fee, total, how it is paid and where it goes, as a WhatsApp
 * message. Sent after a chat checkout (when the seller's `receipts_enabled`), or by an agent for any order. A free-form
 * message: only inside the 24-hour window; outside it nothing is sent and the order's timeline says why.
 */
final class Receipts
{
    public function __construct(private readonly OrderReader $orders, private readonly ChatMessenger $messenger) {}

    /**
     * @return array{order_id: string, number: string, language: string, text: string, lines: list<array<string, mixed>>, subtotal: int, discount: int, shipping: int, total: int, cod_amount: int, currency: string, payment_method: string}
     */
    public function show(string $orderId, ?string $language = null): array
    {
        $r = $this->orders->receipt($orderId) ?? throw Problem::notFound();
        $language ??= SellingSettings::current()->language;

        return [
            'order_id' => $r['id'], 'number' => $r['number'], 'language' => $language, 'text' => self::text($r, $language),
            'lines' => array_map(fn (array $i): array => ['title' => $i['title'], 'variant' => $i['variant'], 'quantity' => $i['quantity'], 'unit_price' => $i['unit_price'], 'total' => $i['total']], $r['items']),
            'subtotal' => $r['subtotal'], 'discount' => $r['discount'], 'shipping' => $r['shipping'], 'total' => $r['total'],
            'cod_amount' => $r['cod_amount'], 'currency' => $r['currency'], 'payment_method' => $r['payment_method'],
        ];
    }

    /**
     * Sends the receipt to the order's customer. `$strict` (a person asked): 409 when it can't go now.
     *
     * @return array{result: 'sent'|'skipped', message_id: string|null, reason: string|null}
     */
    public function send(string $orderId, ?string $actorId, bool $strict): array
    {
        $r = $this->orders->receipt($orderId) ?? throw Problem::notFound();
        $message = new TextMessage(self::text($r, SellingSettings::current()->language));
        if ($strict) {
            $id = $this->messenger->sendOrFail($r['contact_id'], [$message], $actorId)[0];
            OrderTimeline::add($r['id'], 'receipt_sent', $actorId, ['message_id' => $id]);

            return ['result' => 'sent', 'message_id' => $id, 'reason' => null];
        }
        $ids = $this->messenger->sendIfOpen($r['contact_id'], [$message]);
        if ($ids === null) {
            OrderTimeline::add($r['id'], 'receipt_skipped', null, ['reason' => 'window-closed']);

            return ['result' => 'skipped', 'message_id' => null, 'reason' => 'window-closed'];
        }
        OrderTimeline::add($r['id'], 'receipt_sent', null, ['message_id' => $ids[0]]);

        return ['result' => 'sent', 'message_id' => $ids[0], 'reason' => null];
    }

    /**
     * @param  array{number: string, currency: string, payment_method: string, subtotal: int, shipping: int, discount: int, total: int, cod_amount: int, address_line: string|null, items: list<array{title: string, variant: string|null, quantity: int, total: int}>}  $r
     */
    public static function text(array $r, string $language): string
    {
        $money = fn (int $minor): string => WorkspaceLocale::money($minor, $r['currency'], $language);
        $t = fn (string $key, array $vars = []): string => (string) trans('selling::selling.'.$key, $vars, $language);
        $lines = ['🧾 '.$t('receipt_title', ['number' => $r['number']])];
        foreach (array_slice($r['items'], 0, 30) as $i) {
            $lines[] = $t('cart_line', ['quantity' => $i['quantity'], 'title' => $i['title'].($i['variant'] !== null && $i['variant'] !== '' ? ' ('.$i['variant'].')' : ''), 'total' => $money($i['total'])]);
        }
        $lines[] = '';
        $lines[] = $t('subtotal', ['amount' => $money($r['subtotal'])]);
        if ($r['discount'] > 0) {
            $lines[] = $t('discount', ['amount' => $money($r['discount'])]);
        }
        $lines[] = $r['shipping'] > 0 ? $t('shipping', ['amount' => $money($r['shipping'])]) : $t('shipping_free');
        $lines[] = $t('total', ['amount' => $money($r['total'])]);
        $lines[] = $r['payment_method'] === 'cod' ? $t('receipt_payment_cod', ['amount' => $money($r['cod_amount'])]) : $t('receipt_payment_prepaid');
        if ($r['address_line'] !== null && trim($r['address_line']) !== '') {
            $lines[] = $t('receipt_address', ['address' => trim($r['address_line'])]);
        }
        $lines[] = '';
        $lines[] = $t('receipt_thanks');

        return mb_substr(implode("\n", $lines), 0, 4096);
    }
}
