<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Modules\Couriers\Domain\RescueStatus;
use Modules\Couriers\Infrastructure\Models\Rescue;

/**
 * Delivery rescues in privacy requests (#196): the customer's phone and the address they typed in the chat. Redaction
 * clears both and closes a rescue still waiting, so nothing more is sent.
 */
final class CouriersPersonalData implements PersonalDataSource
{
    public function name(): string
    {
        return 'delivery_rescues';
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

        return array_values(Rescue::query()->whereIn('customer_phone', $subject->phones)->orderBy('created_at')->get()
            ->map(fn (Rescue $r): array => [
                'asked_at' => $r->created_at?->toIso8601String(), 'attempt' => $r->attempt, 'status' => $r->status->value,
                'answer' => $r->answer, 'chosen_date' => $r->chosen_date?->toDateString(), 'address_text' => $r->address_text,
            ])->all());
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

        return $count;
    }
}
