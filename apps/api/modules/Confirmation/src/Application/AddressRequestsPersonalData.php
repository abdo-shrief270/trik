<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Modules\Confirmation\Infrastructure\Models\AddressRequest;

/** Address requests in privacy requests (#108): what the customer wrote and the location pin they sent. */
final class AddressRequestsPersonalData implements PersonalDataSource
{
    public function name(): string
    {
        return 'address_requests';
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

        return array_values(AddressRequest::query()->whereIn('contact_phone', $subject->phones)->orderBy('created_at')->get()
            ->map(fn (AddressRequest $r): array => [
                'asked_at' => $r->created_at?->toIso8601String(), 'status' => $r->status->value, 'text' => $r->text, 'location' => $r->location,
            ])->all());
    }

    public function redact(DataSubject $subject): int
    {
        if ($subject->phones === []) {
            return 0;
        }

        return AddressRequest::query()->whereIn('contact_phone', $subject->phones)
            ->update(['text' => null, 'location' => null, 'contact_phone' => '', 'updated_at' => now()]);
    }
}
