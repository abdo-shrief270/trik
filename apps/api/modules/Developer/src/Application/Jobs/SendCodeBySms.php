<?php

declare(strict_types=1);

namespace Modules\Developer\Application\Jobs;

use App\Support\Messaging\SmsSender;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Developer\Infrastructure\Models\OtpCode;

/**
 * A one-time code by SMS (#287), from the queue (never inside the request). The job carries the code, so it is
 * encrypted on the queue and in failed_jobs; the code is never logged. Skipped when the code was meanwhile used,
 * expired or replaced.
 */
final class SendCodeBySms implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(public readonly string $workspaceId, public readonly string $otpId, public readonly string $phone, public readonly string $code)
    {
        $this->onQueue((string) config('developer.queue', 'default'));
    }

    public function handle(TenantContext $context, SmsSender $sms): void
    {
        $context->run($this->workspaceId, function () use ($sms): void {
            $row = OtpCode::query()->find($this->otpId);
            if ($row === null || $row->status !== 'pending' || $row->expires_at->isPast()) {
                return;
            }
            $sms->send($this->phone, (string) trans('developer::otp.sms', ['code' => $this->code], $row->language === 'en' ? 'en' : 'ar'));
        });
    }
}
