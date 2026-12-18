<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\StockAlert;

/**
 * Selling in privacy requests (WP23): a customer's carts (what they chose, the address they gave) and back-in-stock
 * alerts. Redaction removes the carts' addresses and notes and cancels the waiting alerts; deleting the contact deletes
 * both (foreign keys).
 */
final class SellingPersonalData implements PersonalDataSource
{
    public function __construct(private readonly ContactDirectory $contacts) {}

    public function name(): string
    {
        return 'selling';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        $ids = $this->contactIds($subject);
        if ($ids === []) {
            return [];
        }

        return [
            'carts' => array_values(Cart::query()->whereIn('contact_id', $ids)->orderBy('created_at')->get()->map(fn (Cart $c): array => [
                'created_at' => $c->created_at->toIso8601String(), 'status' => $c->status, 'items' => $c->items, 'address' => $c->address, 'note' => $c->note,
                'order_id' => $c->order_id,
            ])->all()),
            'stock_alerts' => array_values(StockAlert::query()->whereIn('contact_id', $ids)->orderBy('created_at')->get()->map(fn (StockAlert $a): array => [
                'product_id' => $a->product_id, 'status' => $a->status, 'consent_source' => $a->consent_source, 'consented_at' => $a->consented_at->toIso8601String(),
            ])->all()),
        ];
    }

    public function redact(DataSubject $subject): int
    {
        $ids = $this->contactIds($subject);
        if ($ids === []) {
            return 0;
        }
        $count = Cart::query()->whereIn('contact_id', $ids)->update(['address' => null, 'note' => null, 'updated_at' => now()]);
        $count += StockAlert::query()->whereIn('contact_id', $ids)->where('status', 'waiting')->update(['status' => 'cancelled', 'outcome' => 'redacted', 'updated_at' => now()]);

        return $count;
    }

    /** @return list<string> */
    private function contactIds(DataSubject $subject): array
    {
        return $subject->phones === [] ? [] : array_values($this->contacts->idsForPhones($subject->phones));
    }
}
