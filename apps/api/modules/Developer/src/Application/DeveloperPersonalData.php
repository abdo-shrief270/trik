<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Developer logs in privacy requests (#293): one-time codes sent to the person (never the code, only when and how) and
 * webhook deliveries that carried their number. A direct erasure (`erase`) deletes both; a store's request leaves them
 * (they age out anyway: codes after 7 days, deliveries after 30, `developer:sweep --prune`).
 */
final class DeveloperPersonalData implements PersonalDataSource
{
    public function name(): string
    {
        return 'developer_logs';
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
        $codes = DB::table('developer_otp_codes')->whereIn('phone', $subject->phones)->orderBy('created_at')->limit(1000)
            ->get(['channel', 'status', 'created_at', 'verified_at']);

        return [
            'one_time_codes' => array_values($codes->map(fn (object $c): array => (array) $c)->all()),
            'webhook_deliveries' => $this->deliveries($subject)->count(),
        ];
    }

    public function redact(DataSubject $subject): int
    {
        if (! $subject->erase || $subject->phones === []) {
            return 0;
        }

        return DB::table('developer_otp_codes')->whereIn('phone', $subject->phones)->delete() + $this->deliveries($subject)->delete();
    }

    /** Deliveries whose payload names one of the numbers (the last 9 digits: every way a number is written). */
    private function deliveries(DataSubject $subject): Builder
    {
        $tails = array_values(array_filter(array_map(fn (string $p): string => substr((string) preg_replace('/\D/', '', $p), -9), $subject->phones), fn (string $t): bool => strlen($t) === 9));

        return DB::table('developer_webhook_deliveries')->where(function ($q) use ($tails): void {
            $q->whereRaw('false');
            foreach ($tails as $tail) {
                $q->orWhere(DB::raw('payload::text'), 'like', '%'.$tail.'%');
            }
        });
    }
}
