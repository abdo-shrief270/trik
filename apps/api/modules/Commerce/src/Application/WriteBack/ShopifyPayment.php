<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

use Closure;
use Modules\Addresses\Domain\Currency;
use Modules\Commerce\Application\Shopify\ShopifyOrderEdits;
use Modules\Commerce\Application\Shopify\ShopifyQueries;
use Modules\Commerce\Domain\Money;
use Modules\Orders\Application\OrderSnapshot;

/**
 * Tells Shopify what the customer paid through Trik (#191, #215), so that what the order still owes there is what the
 * courier collects.
 *
 * As a payment on the order where Shopify takes it: all that is still owed on every plan, a part of it (a deposit) on
 * Shopify Plus only. Elsewhere the order keeps its full amount, and Trik puts what was paid and what is left to collect in
 * the order's note, with a tag. What Shopify has received already counts whoever recorded it, so a retry, or a payment the
 * seller entered by hand, is never recorded twice.
 */
final class ShopifyPayment
{
    public const string TAG = 'trik-deposit-paid';

    /** @param Closure(string, array<string, mixed>, string): array<string, mixed> $call runs a document, its user errors refused */
    public function __construct(private readonly Closure $call) {}

    /** @return list<string> what was written: payment, payment-note */
    public function write(string $gid, OrderSnapshot $order): array
    {
        $state = ($this->call)(ShopifyOrderEdits::PAYMENT_STATE, ['id' => $gid], '');
        $now = (array) ($state['order'] ?? []);
        if ($now === [] || ($now['cancelledAt'] ?? null) !== null) {
            return []; // deleted or cancelled there: nobody collects anything
        }
        $done = [];
        $missing = $order->amountPaid - $this->minor($now, 'totalReceivedSet', $order->currency);
        $owed = $this->minor($now, 'totalOutstandingSet', $order->currency);
        $sameCurrency = ($now['currencyCode'] ?? null) === $order->currency && ($now['presentmentCurrencyCode'] ?? null) === $order->currency;
        // a card the seller still has to capture (AUTHORIZED) pays the order itself: a payment beside it would be a second one
        $unpaid = in_array($now['displayFinancialStatus'] ?? null, ['PENDING', 'PARTIALLY_PAID', 'EXPIRED'], true);
        if ($missing > 0 && $sameCurrency && $unpaid && $missing <= $owed) {
            $answer = null;
            if ($missing === $owed) {
                $answer = ($this->call)(ShopifyOrderEdits::PAY_REST, ['id' => $gid], 'orderCreateManualPayment');
            } elseif (data_get($state, 'shop.plan.shopifyPlus') === true) {
                $answer = ($this->call)(ShopifyOrderEdits::PAY_PART, ['id' => $gid, 'amount' => ['amount' => Currency::plain($missing, $order->currency), 'currencyCode' => $order->currency]], 'orderCreateManualPayment');
            }
            if ($answer !== null) {
                $now = [...$now, ...(array) data_get($answer, 'orderCreateManualPayment.order', [])];
                $done[] = 'payment';
            }
        }

        // the note says it wherever Shopify itself would have the courier collect another amount
        $line = $this->minor($now, 'totalOutstandingSet', $order->currency) === $order->codAmount && $sameCurrency ? null : StoreNotes::payment($order);
        if ($this->note($gid, (string) ($now['note'] ?? ''), $line) && $line !== null) {
            $done[] = 'payment-note';
        }

        return $done;
    }

    /** Trik's own line in the order's note, the seller's text kept; true when it changed. */
    private function note(string $gid, string $note, ?string $line): bool
    {
        $rest = array_filter(preg_split('/\R/u', $note) ?: [], fn (string $l): bool => ! str_starts_with(trim($l), StoreNotes::PAID));
        $new = trim(implode("\n", $line === null ? $rest : [...$rest, $line]));
        $had = str_contains($note, StoreNotes::PAID);
        if ($new === trim($note) || ($line === null && ! $had)) {
            return false;
        }
        ($this->call)(ShopifyQueries::ORDER_UPDATE, ['input' => ['id' => $gid, 'note' => $new]], 'orderUpdate');
        ($this->call)($line === null ? ShopifyQueries::TAGS_REMOVE : ShopifyQueries::TAGS_ADD, ['id' => $gid, 'tags' => [self::TAG]], $line === null ? 'tagsRemove' : 'tagsAdd');

        return true;
    }

    /** @param array<string, mixed> $order */
    private function minor(array $order, string $set, string $currency): int
    {
        $amount = data_get($order, $set.'.shopMoney.amount');

        return is_string($amount) || is_int($amount) || is_float($amount) ? Money::minor($amount, $currency) : 0;
    }
}
