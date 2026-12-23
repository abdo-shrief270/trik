<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Modules\Platform\Infrastructure\Notifications\PlatformAlertNotice;
use Throwable;

/**
 * Where operational alerts go, synchronously (never the queue: an alert about the queue can't wait in it).
 *
 * - The webhook (`trik.alerts.webhook_url`, a healthchecks.io-style dead man's switch): the URL after each good run,
 *   `<url>/fail` when an alert opens and with each reminder. Silence (no good run) is the alert for "the scheduler or
 *   this watch stopped". Body: counts, queue and job class names only.
 * - Email to Trik's owner staff (PlatformAlertNotice), one each.
 *
 * Failures are logged by exception class only: an HTTP client's message holds the URL, which is a secret.
 */
final class AlertChannels
{
    public function __construct(private readonly StaffDirectory $staff) {}

    /**
     * A good run: no alert open.
     *
     * @param  array<string, mixed>  $body
     */
    public function healthy(array $body): void
    {
        $url = $this->url();
        if ($url !== null) {
            $this->post($url, $body);
        }
    }

    /**
     * @param  'opened'|'reminder'|'recovered'  $kind
     * @param  array<string, mixed>  $reading
     * @param  Closure(): ?string  $latestError  the newest failure's exception class (never its message), for the email only
     * @return bool handled: at least one channel took it, or none is configured (nothing to retry)
     */
    public function notify(string $kind, string $key, string $since, array $reading, Closure $latestError): bool
    {
        $url = $this->url();
        $people = $this->staff->ownerRecipients();
        $sent = 0;
        // recovery needs no /fail: the next good run pings the URL
        if ($url !== null && $kind !== 'recovered') {
            $sent += (int) $this->post(rtrim($url, '/').'/fail', ['alert' => $key, 'event' => $kind, 'since' => $since, ...$reading]);
        }
        if ($people !== []) {
            $error = $kind === 'recovered' ? null : $latestError();
            foreach ($people as $to) {
                try {
                    Notification::route('mail', $to->email)->notifyNow((new PlatformAlertNotice($kind, $key, $since, $reading, $error))->to($to->name, $to->locale));
                    $sent++;
                } catch (Throwable $e) {
                    Log::warning('platform:watch could not email an alert', ['alert' => $key, 'event' => $kind, 'error' => $e::class]);
                }
            }
        }

        return $sent > 0 || ($url === null && $people === []);
    }

    /** @param array<string, mixed> $body */
    private function post(string $url, array $body): bool
    {
        try {
            return Http::timeout(5)->connectTimeout(3)->retry(2, 200, throw: false)->asJson()->post($url, $body)->successful();
        } catch (Throwable $e) {
            Log::warning('platform:watch could not reach the alert URL', ['error' => $e::class]);

            return false;
        }
    }

    private function url(): ?string
    {
        $url = trim((string) config('trik.alerts.webhook_url'));

        return $url !== '' ? $url : null;
    }
}
