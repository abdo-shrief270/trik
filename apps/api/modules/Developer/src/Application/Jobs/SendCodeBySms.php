<?php

declare(strict_types=1);

namespace Modules\Developer\Application\Jobs;

use App\Support\Messaging\SmsNotTaken;
use App\Support\Messaging\SmsSender;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Developer\Infrastructure\Models\OtpCode;
use Throwable;

/**
 * A one-time code by SMS (#287), from the queue (never inside the request). The job carries the code, so it is
 * encrypted on the queue and in failed_jobs; the code is never logged. Skipped when the code was meanwhile used or expired.
 *
 * At most once: the row says that the code went to the gateway before it does. A worker that is killed there, or a gateway that gives no clear
 * answer, leaves it at that: the code may have arrived, and is good if it did; otherwise the customer asks for a new one after 30 seconds. Only
 * what the gateway surely didn't take (SmsNotTaken) is tried again.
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
            $claimed = OtpCode::query()->whereKey($this->otpId)->where('status', 'pending')->where('expires_at', '>', now())->whereNull('sms_claimed_at')
                ->update(['sms_claimed_at' => now()]);
            if ($claimed === 0) {
                return;
            }
            $language = OtpCode::query()->whereKey($this->otpId)->value('language');
            try {
                $sms->send($this->phone, (string) trans('developer::otp.sms', ['code' => $this->code], $language === 'en' ? 'en' : 'ar'));
            } catch (SmsNotTaken $e) {
                OtpCode::query()->whereKey($this->otpId)->update(['sms_claimed_at' => null]);

                throw $e;
            } catch (Throwable $e) {
                // its text isn't logged: a gateway may repeat the message in it
                Log::warning('developer.otp_sms_unclear', ['otp' => $this->otpId, 'error' => class_basename($e)]);
            }
        });
    }
}
