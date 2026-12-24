<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Domain\RefToken;
use Modules\Channels\Domain\WhatsAppLink;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Confirmation\Infrastructure\Models\OrderCode;
use Modules\Orders\Application\OrderReader;
use Modules\WhatsApp\Application\NumberDirectory;

/**
 * "Confirm on WhatsApp" on the shop's thank-you page: a wa.me link to the shop's number whose message carries a code
 * (as a chat link's: "ref: k7x2q9ab3m") that ties it to one order of the store.
 *
 * Asking for a link never reads the order, so the answer can't tell whether an order exists or anything about it. The code
 * counts only when all of it holds: it was made here and has not expired or been used, the message is word for word the one
 * Trik wrote (a shopper who changed it said something else: a person reads it), it came to the number of the link, and
 * from the order's own phone. Then it is a yes like the button's (ConfirmationEngine): a hold, the address, the risk
 * line and the deposit still apply.
 */
final class ShopperCodes
{
    public function __construct(private readonly NumberDirectory $numbers, private readonly OrderReader $orders, private readonly ConfirmationEngine $engine) {}

    /**
     * @param  string  $externalId  Orders' form of the store's order id
     * @param  string|null  $number  the order number to write in the message, as the store says it
     * @param  'ar'|'en'  $language
     * @return array{url: string, expires_at: string}
     *
     * @throws Problem 409 whatsapp-not-connected
     */
    public function link(string $source, string $externalId, ?string $number, string $language): array
    {
        $numberId = ConfirmationSettings::current()->number_id;
        $numberId = $numberId !== null && $this->numbers->isActive($numberId) ? $numberId : $this->numbers->defaultNumberId();
        $phone = $numberId === null ? null : $this->numbers->phoneDigits($numberId);
        if ($numberId === null || $phone === null) {
            throw Problem::conflict('whatsapp-not-connected', 'No WhatsApp number is connected.');
        }
        $number = $number === null ? '' : trim((string) preg_replace('/\s+/u', ' ', $number));
        $words = trim(trans('confirmation::shopper.confirm', ['number' => $number === '' ? '' : (str_starts_with($number, '#') ? $number : '#'.$number)], $language));

        $code = DB::transaction(function () use ($source, $externalId, $numberId, $words): OrderCode {
            // one live code per order and message: opening the page again gives the same link
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["order-code:{$source}:{$externalId}"]);
            foreach (OrderCode::query()->where('source', $source)->where('external_id', $externalId)->where('number_id', $numberId)
                ->whereNull('used_at')->where('expires_at', '>', now()->addMinutes(10))->orderByDesc('created_at')->limit(4)->get() as $live) {
                if ($live->text_hash === self::fingerprint(RefToken::append($words, $live->code))) {
                    return $live;
                }
            }
            $new = LinkCode::make();

            return OrderCode::query()->create([
                'code' => $new, 'source' => $source, 'external_id' => $externalId, 'number_id' => $numberId,
                'text_hash' => self::fingerprint(RefToken::append($words, $new)),
                'expires_at' => now()->addMinutes(max(15, (int) config('trik.confirmation.shopper_code_minutes', 120))),
            ]);
        });

        return ['url' => (string) WhatsAppLink::to($phone, RefToken::append($words, $code->code)), 'expires_at' => $code->expires_at->toIso8601String()];
    }

    /**
     * The code a customer's message may carry; null for most messages, without a query, and where the store pages are off
     * (a chat link's code looks the same: those shops' messages cost nothing more than before).
     */
    public static function in(?string $text): ?string
    {
        $code = RefToken::find($text);

        return $code !== null && Features::enabled('store_pages', app(TenantContext::class)->id()) ? $code : null;
    }

    /** What the message says, compared without its line breaks and spacing (WhatsApp and phones trim them). */
    public static function fingerprint(string $text): string
    {
        return hash('sha256', trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * Which of these messages are, word for word, a thank-you page's confirmation: they are answered as a yes (confirm()),
     * so they are not also taken as an address, as the words of a change, or as a customer who wrote something and stops the
     * ladder. One query, and none for most batches.
     *
     * @param  list<array{message_id: string, text: string|null}>  $messages
     * @return list<string> their message ids
     */
    public function confirming(array $messages): array
    {
        $byCode = [];
        foreach ($messages as $m) {
            $code = self::in($m['text']);
            if ($code !== null) {
                $byCode[$code][] = $m;
            }
        }
        if ($byCode === []) {
            return [];
        }
        $ids = [];
        foreach (OrderCode::query()->whereIn('code', array_map(strval(...), array_keys($byCode)))->whereNull('used_at')->where('expires_at', '>', now())->get(['code', 'text_hash']) as $row) {
            foreach ($byCode[$row->code] as $m) {
                if ($row->text_hash === self::fingerprint((string) $m['text'])) {
                    $ids[] = $m['message_id'];
                }
            }
        }

        return $ids;
    }

    /**
     * The shopper sent the message, received at $at (the order may only arrive after the code's time). Single use; a message
     * that doesn't count leaves the code as it was.
     *
     * @return 'done'|'ignored'|'no_order' `no_order`: the store hasn't sent the order yet, try again in a moment
     */
    public function confirm(string $code, string $textHash, string $fromPhone, string $numberId, int $at): string
    {
        return DB::transaction(function () use ($code, $textHash, $fromPhone, $numberId, $at): string {
            $row = OrderCode::query()->where('code', $code)->lockForUpdate()->first();
            if ($row === null || $row->used_at !== null || $row->expires_at->getTimestamp() < $at || $row->number_id !== $numberId || ! hash_equals($row->text_hash, $textHash)) {
                return 'ignored';
            }
            $order = $this->orders->findByExternal($row->source, $row->external_id);
            if ($order === null) {
                return 'no_order'; // the caller tries again for a while
            }
            if ($order->customerPhone !== $fromPhone) {
                return 'ignored'; // somebody else's phone proves nothing: a person reads the message in the inbox
            }
            $row->update(['used_at' => now()]);
            $this->engine->confirmedInShop($order->id, $fromPhone, $numberId);

            return 'done';
        });
    }

    /** Codes past their time are of no use to anyone (the scheduler, every hour). */
    public static function pruneSql(): string
    {
        return "delete from confirmation_order_codes where expires_at < now() - interval '7 days'";
    }
}
