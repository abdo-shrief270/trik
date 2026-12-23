<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Support\Facades\DB;
use Modules\Couriers\Domain\RescueStatus;
use Modules\Couriers\Infrastructure\Models\Rescue;
use Modules\Couriers\Infrastructure\Models\ReturnRequest;
use Modules\Orders\Application\OrderReader;

/**
 * Couriers in privacy requests, found by the customer's phone:
 *  - delivery rescues (#196): the phone and the address they typed in the chat. Redaction clears both and closes a rescue
 *    still waiting, so nothing more is sent.
 *  - returns and exchanges (#197): the photos of the parcel (the stored files are deleted, not just forgotten), the
 *    customer's reason in their words and the team's decision note (typed freely, it may name or describe the person).
 *    The return itself stays (the seller's books: kind, status, items, refund), without the phone.
 */
final class CouriersPersonalData implements PersonalDataSource
{
    public function __construct(private readonly OrderReader $orders) {}

    public function name(): string
    {
        return 'couriers';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        if ($subject->phones === []) {
            return [];
        }
        $this->fillReturnPhones();

        return [
            'rescues' => array_values(Rescue::query()->whereIn('customer_phone', $subject->phones)->orderBy('created_at')->get()
                ->map(fn (Rescue $r): array => [
                    'asked_at' => $r->created_at?->toIso8601String(), 'attempt' => $r->attempt, 'status' => $r->status->value,
                    'answer' => $r->answer, 'chosen_date' => $r->chosen_date?->toDateString(), 'address_text' => $r->address_text,
                ])->all()),
            'returns' => array_values(ReturnRequest::query()->whereIn('customer_phone', $subject->phones)->orderBy('created_at')->get()
                ->map(fn (ReturnRequest $r): array => [
                    'requested_at' => $r->created_at?->toIso8601String(), 'kind' => $r->kind, 'status' => $r->status->value,
                    'reason_code' => $r->reason_code, 'reason' => $r->reason, 'items' => $r->items, 'photos' => count($r->photos),
                    'decision_note' => $r->decision_note,
                ])->all()),
        ];
    }

    public function redact(DataSubject $subject): int
    {
        if ($subject->phones === []) {
            return 0;
        }
        $open = [RescueStatus::Scheduled->value, RescueStatus::Sent->value, RescueStatus::AwaitingAddress->value];
        $count = 0;
        foreach (Rescue::query()->whereIn('customer_phone', $subject->phones)->get() as $r) {
            $r->fill(['customer_phone' => '', 'address_text' => null]);
            if (in_array($r->status->value, $open, true)) {
                $r->fill(['status' => RescueStatus::Closed, 'reason' => 'erased']);
            }
            $r->save();
            $count++;
        }

        $this->fillReturnPhones();
        foreach (ReturnRequest::query()->whereIn('customer_phone', $subject->phones)->get() as $r) {
            // the row now, the bytes once the whole request commits (it runs in one transaction over every source): a
            // rolled-back erasure leaves the return as it was, never a row pointing at photos that are gone
            $photos = $r->photos;
            DB::transaction(function () use ($r, $photos): void {
                $r->fill(['customer_phone' => '', 'photos' => [], 'reason' => null, 'decision_note' => null])->save();
                DB::afterCommit(fn () => Returns::deletePhotos($photos));
            });
            $count++;
        }

        return $count;
    }

    /**
     * Returns recorded without the phone (by the previous release, during a deploy): the phone from their order, while
     * the order still has it. A handful at most.
     */
    private function fillReturnPhones(): void
    {
        $missing = [];
        foreach (ReturnRequest::query()->whereNull('customer_phone')->limit(500)->get(['id', 'order_id']) as $r) {
            $missing[$r->id] = $r->order_id;
        }
        if ($missing === []) {
            return;
        }
        $orders = $this->orders->many(array_values(array_unique($missing)));
        foreach ($missing as $id => $orderId) {
            // '' when the order is gone or already anonymised: looked at once, never matched
            ReturnRequest::query()->whereKey($id)->update(['customer_phone' => $orders[$orderId]->customerPhone ?? '']);
        }
    }
}
