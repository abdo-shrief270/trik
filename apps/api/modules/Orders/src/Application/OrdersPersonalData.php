<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderChangeRequest;
use Modules\Orders\Infrastructure\Models\OrderItem;

/**
 * Orders in privacy requests. A request from a store covers that store's orders only (its source and
 * order ids, or the customer's phone within that source); chat orders are the seller's own records.
 *
 * Redaction anonymises the customer on the order (name, phone, address, note, and free-text reasons
 * in the timeline) and keeps what isn't personal: items, amounts, statuses and dates, which the seller
 * still needs for their books (Shopify keeps redacted orders the same way). A direct erasure (#293) also moves the
 * orders to the workspace's erased-customer placeholder, so the person's contact can be deleted.
 */
final class OrdersPersonalData implements PersonalDataSource
{
    public function __construct(private readonly ContactDirectory $contacts, private readonly OrderExports $exports) {}

    public function name(): string
    {
        return 'orders';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        if ($subject->orderIds === []) {
            return $subject;
        }

        $phones = [];
        foreach (array_chunk($subject->orderIds, 1000) as $ids) {
            $q = Order::query()->whereIn('external_id', $ids);
            if ($subject->orderSource !== null) {
                $q->where('source', $subject->orderSource);
            }
            array_push($phones, ...$q->where('customer_phone', '!=', '')->distinct()->pluck('customer_phone')->map(fn (mixed $p): string => (string) $p)->all());
        }

        return $subject->withPhones(array_values(array_unique($phones)));
    }

    public function export(DataSubject $subject): array
    {
        $out = [];
        $this->matching($subject)->orderBy('placed_at')->chunkById(500, function ($orders) use (&$out): void {
            $items = OrderItem::query()->whereIn('order_id', $orders->pluck('id'))->orderBy('position')->get()->groupBy('order_id');
            $changes = OrderChangeRequest::query()->whereIn('order_id', $orders->pluck('id'))->whereNotNull('customer_text')->orderBy('created_at')->get()->groupBy('order_id');

            foreach ($orders as $o) {
                /** @var Order $o */
                $out[] = [
                    'number' => $o->number,
                    'source' => $o->source->value,
                    'external_id' => $o->external_id,
                    'placed_at' => $o->placed_at->toIso8601String(),
                    'status' => $o->status->value,
                    'customer_name' => $o->customer_name,
                    'customer_phone' => $o->customer_phone,
                    'address' => $o->address,
                    'note' => $o->note,
                    'payment_method' => $o->payment_method,
                    'currency' => $o->currency,
                    'total' => $o->total,
                    'courier' => $o->courier,
                    'tracking_number' => $o->tracking_number,
                    'items' => ($items[$o->id] ?? collect())->map(fn (OrderItem $i): array => [
                        'title' => $i->title, 'variant' => $i->variant, 'quantity' => $i->quantity, 'unit_price' => $i->unit_price,
                    ])->values()->all(),
                    // what the customer asked to change over WhatsApp (#111), in their words
                    'change_requests' => ($changes[$o->id] ?? collect())->map(fn (OrderChangeRequest $r): array => [
                        'kind' => $r->kind, 'text' => $r->customer_text, 'status' => $r->status->value, 'at' => $r->created_at?->toIso8601String(),
                    ])->values()->all(),
                ];
            }
        });

        return $out;
    }

    public function redact(DataSubject $subject): int
    {
        $count = 0;
        $placeholder = $subject->erase ? $this->contacts->erasedPlaceholder() : null;
        $this->matching($subject)->select('id')->chunkById(500, function ($orders) use (&$count, $placeholder): void {
            $ids = $orders->pluck('id')->all();

            DB::transaction(function () use ($ids, $placeholder): void {
                Order::query()->whereIn('id', $ids)->update([
                    ...($placeholder !== null ? ['contact_id' => $placeholder] : []),
                    'customer_name' => null,
                    'customer_phone' => '',
                    'address' => '{}',
                    'address_check' => null, // what the normaliser read holds the address too
                    'address_confidence' => null,
                    'note' => null,
                    'updated_at' => now(),
                ]);
                // the customer's own words asking for a change (#111)
                OrderChangeRequest::query()->whereIn('order_id', $ids)->update(['customer_text' => null, 'contact_phone' => '', 'reason' => null, 'updated_at' => now()]);
                // cancel reasons and the like are typed freely by people: they may name the customer. The timeline
                // is append-only for the app role; this narrow function only drops `reason` in this workspace.
                DB::select('select orders_redact_event_reasons(?::uuid[])', ['{'.implode(',', $ids).'}']);
            });

            $count += count($ids);
        });
        if ($count > 0) {
            $this->exports->forgetFiles(); // CSV files made before still name the customer
        }

        return $count;
    }

    /** @return Builder<Order> */
    private function matching(DataSubject $subject): Builder
    {
        $q = Order::query();

        if ($subject->orderIds === [] && $subject->phones === []) {
            return $q->whereRaw('false');
        }
        if ($subject->orderSource !== null) {
            $q->where('source', $subject->orderSource);
        }

        // an erasure also takes every order of the person's contact (its phone on an order may differ), or the
        // contact couldn't be deleted (orders reference it)
        $contactIds = $subject->erase ? $this->contacts->idsForPhones(array_values(array_diff($subject->phones, [ContactDirectory::ERASED_PHONE]))) : [];

        return $q->where(function (Builder $w) use ($subject, $contactIds): void {
            if ($subject->orderIds !== []) {
                $w->whereIn('external_id', $subject->orderIds);
            }
            if ($subject->phones !== []) {
                $w->orWhereIn('customer_phone', $subject->phones);
            }
            if ($contactIds !== []) {
                $w->orWhereIn('contact_id', $contactIds);
            }
        });
    }
}
