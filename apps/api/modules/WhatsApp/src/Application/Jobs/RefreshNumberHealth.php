<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\NumberHealth;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/** Refreshes one number's health (#54), in its workspace (dispatched inside it: QueueTenancy carries it). */
final class RefreshNumberHealth implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [300];

    public function __construct(public readonly string $numberId)
    {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    public function handle(NumberHealth $health): void
    {
        DB::transaction(function () use ($health): void {
            $number = WhatsAppNumber::query()->whereKey($this->numberId)->where('status', 'active')->lockForUpdate()->first();
            if ($number !== null && ! $number->is_test) {
                $health->refresh($number);
            }
        });
    }
}
