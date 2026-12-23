<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Commerce\InStockProducts;
use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\CampaignClock;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Selling\Infrastructure\Models\SellingSettings;
use Modules\Selling\Infrastructure\Models\StockAlert;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Back-in-stock alerts (#199): a customer who asked (a "Notify me" tap, or an agent recording their request: consent
 * either way, kept on the alert) hears once when the product is back, then the alert is done. One waiting alert per
 * customer and product (or variant); it lapses after the seller's `stock_alert_days`.
 *
 * Sending (`notifyDue`, on the queue per workspace): inside the 24-hour window a message with "Add to cart"; outside it
 * the seller's approved template when one is set (`back_in_stock_template`), else the alert keeps waiting for the
 * customer to write again (until it lapses). Never to a blocked customer or one who opted out (utility consent revoked).
 * Nothing goes out in quiet hours (`campaigns.quiet_hours`, the workspace's time zone): alerts wait for the first run
 * after them. At most `selling.stock_alerts_per_run` alerts per run and per workspace, least recently tried first (one
 * that still can't go moves to the back); the rest go on the next run.
 */
final class StockAlerts
{
    public function __construct(
        private readonly ProductCatalog $catalog,
        private readonly ChatMessenger $messenger,
        private readonly ContactConsents $consents,
        private readonly ContactDirectory $contacts,
        private readonly CampaignClock $clock,
        private readonly InStockProducts $stock,
    ) {}

    /** @param 'customer_tap'|'agent' $source */
    public function subscribe(string $contactId, string $productId, ?string $variantId, string $source, ?string $actorId): StockAlert
    {
        $product = $this->catalog->find([$productId])[0] ?? throw Problem::invalid(['product_id' => ['No such product for sale in your catalogue.']]);
        if ($variantId !== null && ProductCatalog::variant($product, $variantId) === null) {
            throw Problem::invalid(['variant_id' => ['This product has no such variant.']]);
        }
        $stock = ProductCatalog::stockOf($product, $variantId);
        if ($stock === null || $stock > 0) {
            throw Problem::conflict('in-stock', 'This product is in stock: there is nothing to wait for.');
        }
        $existing = $this->waiting($contactId, $productId, $variantId);
        if ($existing !== null) {
            return $existing;
        }
        $days = SellingSettings::current()->stock_alert_days;
        try {
            return DB::transaction(fn (): StockAlert => StockAlert::query()->create([
                'product_id' => $productId, 'variant_id' => $variantId, 'contact_id' => $contactId, 'status' => 'waiting',
                'consent_source' => $source, 'consented_at' => now(), 'recorded_by' => $actorId, 'expires_at' => now()->addDays($days),
            ]));
        } catch (UniqueConstraintViolationException) {
            return $this->waiting($contactId, $productId, $variantId) ?? throw Problem::conflict('alert-busy', 'Try again.');
        }
    }

    public function cancel(string $id): StockAlert
    {
        $alert = StockAlert::query()->findOrFail($id);
        if ($alert->status === 'waiting') {
            $alert->fill(['status' => 'cancelled', 'outcome' => 'cancelled'])->save();
        }

        return $alert;
    }

    /**
     * Sends the alerts that are due in the active workspace (the product is back), and lapses the old ones.
     *
     * `capped`: the run stopped at `$limit` alerts, so more may be due (the job carries the workspace to the next run).
     *
     * @return array{notified: int, waiting: int, cancelled: int, expired: int, capped: bool}
     */
    public function notifyDue(int $limit): array
    {
        $expired = StockAlert::query()->where('status', 'waiting')->where('expires_at', '<=', now())->update(['status' => 'expired', 'outcome' => 'expired', 'updated_at' => now()]);
        $settings = SellingSettings::current();
        $out = ['notified' => 0, 'waiting' => 0, 'cancelled' => 0, 'expired' => $expired, 'capped' => false];
        // a message nobody is waiting for at this moment: never in quiet hours
        if ($this->clock->quietHours()->isQuiet(CarbonImmutable::now())) {
            return $out;
        }

        // the waiting alerts whose product is active and in stock (asked through Commerce's InStockProducts, never its
        // table), oldest touched first (an alert that had to wait goes to the back)
        $waiting = array_values(array_map('strval', StockAlert::query()->where('status', 'waiting')->distinct()->pluck('product_id')->all()));
        $back = $waiting === [] ? [] : $this->stock->inStock($waiting);
        $alerts = StockAlert::query()->where('status', 'waiting')->whereIn('product_id', $back)
            ->orderBy('updated_at')->orderBy('id')->limit(max(1, $limit))->get();
        if ($alerts->isEmpty()) {
            return $out;
        }
        $out['capped'] = $alerts->count() >= max(1, $limit);
        $products = [];
        foreach ($this->catalog->find(array_values(array_unique($alerts->pluck('product_id')->map(fn (mixed $id): string => (string) $id)->all()))) as $p) {
            $products[$p['id']] = $p;
        }
        $blocked = array_flip(array_map('strval', $this->contacts->blockedIds()->whereIn('id', $alerts->pluck('contact_id')->all())->pluck('id')->all()));

        foreach ($alerts as $alert) {
            $product = $products[$alert->product_id] ?? null;
            $stock = $product === null ? 0 : ProductCatalog::stockOf($product, $alert->variant_id);
            if ($product === null || ($stock !== null && $stock <= 0)) {
                // a variant still out of stock: not yet, and to the back of the line (others in stock go first)
                $alert->touch();

                continue;
            }
            if (isset($blocked[$alert->contact_id]) || ! $this->consents->mayReceive($alert->contact_id, ConsentPurpose::Utility)) {
                $alert->fill(['status' => 'cancelled', 'outcome' => 'opted-out'])->save();
                $out['cancelled']++;

                continue;
            }
            $language = $settings->language;
            $price = ProductCatalog::priceOf($product, $alert->variant_id);
            $variant = $alert->variant_id === null ? null : ProductCatalog::variant($product, $alert->variant_id);
            $title = $product['title'].($variant !== null && $variant['title'] !== '' ? ' — '.$variant['title'] : '');
            $body = (string) trans('selling::selling.back_in_stock', ['title' => $title, 'price' => $price === null ? '—' : WorkspaceLocale::money($price, $product['currency'] ?? 'EGP', $language)], $language);
            $template = $settings->back_in_stock_template === null ? null : new TemplateMessage(
                $settings->back_in_stock_template,
                $settings->back_in_stock_template_language ?? $language,
                [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => mb_substr(self::templateText($title), 0, 200)]]]],
            );
            $ids = $this->messenger->sendIfOpen($alert->contact_id, [StockReplies::productCard($product, $alert->variant_id, $language, mb_substr($body, 0, 1024))], $template);
            if ($ids === null) {
                $alert->forceFill(['outcome' => 'window-closed', 'updated_at' => now()])->save();
                $out['waiting']++;

                continue;
            }
            $alert->fill(['status' => 'notified', 'notified_at' => now(), 'message_id' => $ids[0], 'outcome' => 'sent'])->save();
            $out['notified']++;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function present(StockAlert $a): array
    {
        return [
            'id' => $a->id, 'product_id' => $a->product_id, 'variant_id' => $a->variant_id, 'contact_id' => $a->contact_id, 'status' => $a->status,
            'consent_source' => $a->consent_source, 'consented_at' => $a->consented_at->toIso8601String(), 'recorded_by' => $a->recorded_by,
            'expires_at' => $a->expires_at->toIso8601String(), 'notified_at' => $a->notified_at?->toIso8601String(), 'outcome' => $a->outcome,
            'created_at' => $a->created_at->toIso8601String(),
        ];
    }

    private function waiting(string $contactId, string $productId, ?string $variantId): ?StockAlert
    {
        /** @var StockAlert|null $a */
        $a = StockAlert::query()->where('status', 'waiting')->where('contact_id', $contactId)->where('product_id', $productId)
            ->when($variantId === null, fn ($q) => $q->whereNull('variant_id'), fn ($q) => $q->where('variant_id', $variantId))->first();

        return $a;
    }

    /** Template parameters can't hold new lines, tabs or more than 4 spaces in a row (Meta's 132018). */
    private static function templateText(string $text): string
    {
        return trim((string) preg_replace(['/[\r\n\t]+/u', '/ {5,}/'], [' ', '    '], $text));
    }
}
