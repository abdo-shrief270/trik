<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Application\MediaLibrary;
use Modules\Payments\Infrastructure\Models\Deposit;

/** Deposits in privacy requests (#191, #192): what was asked and paid; redaction deletes the proof images and notes. */
final class DepositsPersonalData implements PersonalDataSource
{
    public function name(): string
    {
        return 'deposits';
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

        return array_values(Deposit::query()->whereIn('customer_phone', $subject->phones)->orderBy('created_at')->get()
            ->map(fn (Deposit $d): array => [
                'asked_at' => $d->created_at?->toIso8601String(), 'amount' => $d->amount, 'currency' => $d->currency, 'status' => $d->status->value,
                'paid_at' => $d->paid_at?->toIso8601String(), 'received_via' => $d->received_via, 'has_proof' => $d->proof_path !== null,
            ])->all());
    }

    public function redact(DataSubject $subject): int
    {
        if ($subject->phones === []) {
            return 0;
        }
        $count = 0;
        foreach (Deposit::query()->whereIn('customer_phone', $subject->phones)->get() as $d) {
            if ($d->proof_media_id !== null) {
                app(MediaLibrary::class)->delete([$d->proof_media_id]); // the bytes, and the workspace's usage
            } elseif ($d->proof_path !== null) {
                Storage::disk((string) $d->proof_disk)->delete($d->proof_path);
            }
            $d->fill(['customer_phone' => '', 'proof_path' => null, 'proof_disk' => null, 'proof_mime' => null, 'proof_media_id' => null, 'note' => null])->save();
            $count++;
        }

        return $count;
    }
}
