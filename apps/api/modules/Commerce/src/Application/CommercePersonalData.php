<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Support\Facades\DB;

/**
 * Store connections in privacy requests. Trik keeps raw copies of store deliveries for 30 days; they
 * hold the customer's details, so redaction deletes the ones about the subject. For a whole store
 * (Shopify's shop/redact) the store itself goes, with its deliveries and order versions.
 */
final class CommercePersonalData implements PersonalDataSource
{
    public function name(): string
    {
        return 'stores';
    }

    /** A whole store reaches every order it ever sent (Orders then finds their phones). */
    public function expand(DataSubject $subject): DataSubject
    {
        if (! $subject->wholeStore || $subject->storeId === null) {
            return $subject;
        }

        $ids = DB::table('commerce_order_versions')->where('store_id', $subject->storeId)->pluck('external_id')
            ->map(fn (mixed $id): string => (string) $id)->all();

        return $subject->withOrderIds(array_values($ids));
    }

    /**
     * Raw deliveries are the store's own copies of the order (the orders export already covers them); the customer
     * records and carts the stores sent (#116, #118, #121) are listed.
     */
    public function export(DataSubject $subject): array
    {
        if ($subject->phones === []) {
            return [];
        }

        return array_filter([
            'store_customers' => DB::table('commerce_customers')->whereIn('phone', $subject->phones)
                ->get(['name', 'phone', 'email', 'orders_count', 'total_spent', 'accepts_marketing', 'source_updated_at'])->map(fn (object $r): array => (array) $r)->all(),
            'store_carts' => DB::table('commerce_carts')->whereIn('phone', $subject->phones)
                ->get(['name', 'phone', 'email', 'items', 'total', 'currency', 'status', 'source_updated_at'])->map(fn (object $r): array => (array) $r)->all(),
        ]);
    }

    public function redact(DataSubject $subject): int
    {
        // store customers and carts with the subject's phone, from every store of the workspace
        $count = 0;
        if ($subject->phones !== []) {
            $count += DB::table('commerce_customers')->whereIn('phone', $subject->phones)->delete();
            $count += DB::table('commerce_carts')->whereIn('phone', $subject->phones)->delete();
        }
        if ($subject->storeId === null) {
            return $count;
        }

        if ($subject->wholeStore) {
            $events = DB::table('commerce_webhook_events')->where('store_id', $subject->storeId)->count();

            // the store's products, customers, carts, keys and webhooks go with it (foreign keys cascade)
            return $count + $events + DB::table('commerce_stores')->where('id', $subject->storeId)->delete();
        }

        foreach (array_chunk($subject->orderIds, 500) as $ids) {
            $count += DB::table('commerce_webhook_events')->where('store_id', $subject->storeId)
                ->where(fn ($q) => $q->whereIn(DB::raw("payload->>'id'"), $ids)->orWhereIn(DB::raw("payload->>'order_id'"), $ids))
                ->delete();
        }
        // the phone in any form the store wrote it (+20 10…, 010…): match on the national digits
        foreach ($subject->phones as $phone) {
            $national = substr($phone, -10);
            if (strlen($national) === 10) {
                $count += DB::table('commerce_webhook_events')->where('store_id', $subject->storeId)
                    ->whereRaw("regexp_replace(payload::text, '[^0-9]', '', 'g') like ?", ['%'.$national.'%'])
                    ->delete();
            }
        }

        return $count;
    }
}
