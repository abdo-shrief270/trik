<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Encryption\UnreadableSecret;
use App\Support\Messaging\PersonalLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\WhatsApp\Application\BroadcastCounters;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Sends a broadcast's queued messages from one number, SendBroadcast::CHUNK at a time, within the number's
 * messages-per-second limit. Each run claims its sends (FOR UPDATE SKIP LOCKED, then a lease of LEASE_SECONDS), so
 * parallel drains never take the same send and a crashed run's sends come back when the lease ends. A send goes out
 * only if it is still queued at that moment (the attempt is counted by the same conditional update): a cancelled
 * broadcast stops at once, and a retried or duplicated job never sends twice. A full batch queues the next run.
 *
 * At most once: a run stops taking sends after RUN_SECONDS (well inside the worker's timeout and the lease), so a run
 * is never killed in the middle of a batch in normal operation and never outlives its lease. If a worker dies anyway
 * while a message is at the provider (attempt counted, no outcome written), that send is "in doubt": the next run marks
 * it failed (`send-outcome-unknown`) instead of sending it again, because the customer may already have it.
 *
 * Memory is flat: one batch at a time, whatever the broadcast's size. Status counters (whatsapp_broadcast_stats) move
 * once per run.
 */
final class DrainBroadcast implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const MAX_SEND_ATTEMPTS = 5;

    public const LEASE_SECONDS = 300;

    /** A run takes no new send after this long (the default worker kills a job at 60 s; a provider call takes ≤ 20 s). */
    public const RUN_SECONDS = 30;

    public function __construct(
        public readonly string $numberId,
        public readonly string $broadcastId,
        public readonly TemplateMessage $template,
    ) {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    /**
     * An unexpected error waits before the next try (never a hot loop for the 12 hours of retryUntil).
     *
     * @var list<int>
     */
    public array $backoff = [5, 30, 60];

    /** Broadcasts can take a while at the number's rate; keep retrying for up to 12 hours. */
    public function retryUntil(): Carbon
    {
        return now()->addHours(12);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // credentials no key can read (#362) don't get better with retries: fail now, once
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(ProviderRegistry $providers): void
    {
        $number = WhatsAppNumber::query()->find($this->numberId);

        if ($number === null) {
            return;
        }

        $counters = new BroadcastCounters;

        try {
            $this->drain($number, $providers, $counters);
        } finally {
            $counters->flush();
        }
    }

    private function drain(WhatsAppNumber $number, ProviderRegistry $providers, BroadcastCounters $counters): void
    {
        try {
            $adapter = $providers->for($number->toConnected());
        } catch (UnreadableSecret $e) {
            // nothing of this broadcast can be sent: say why on each send, then fail the job once (middleware)
            $failed = DB::update(
                "update whatsapp_broadcast_sends set status = 'failed', failed_at = now(), lease_until = null, updated_at = now(), error = ?::jsonb where broadcast_id = ? and status = 'queued'",
                [json_encode(['message' => 'The number\'s credentials can no longer be read: connect it again.', 'retryable' => false, 'http_status' => null, 'code' => 'credentials-unreadable']), $this->broadcastId],
            );
            $counters->move($this->broadcastId, 'queued', 'failed', $failed);

            throw $e;
        } catch (ProviderRequestFailed $e) {
            // the workspace is suspended (#423): its sends wait, unclaimed. The campaigns tick skips suspended workspaces
            // and wakes the broadcast once it is reactivated; the sweep fails what is still queued after 13 hours.
            if ($e->retryable) {
                $this->release(60);
            }

            return;
        }

        $this->failInDoubt($counters);
        $claimed = $this->claim();
        // a customer blocked (#72) after the campaign was queued gets nothing: one query per batch
        $blocked = array_flip(app(BlockedNumbers::class)->blockedAmong(array_values(array_map(fn (object $s): string => (string) $s->contact_phone, $claimed))));
        // personal tracked links (#128): only a campaign whose components carry a marker pays for it
        $personal = str_contains((string) json_encode($this->template->components), PersonalLinks::MARKER) ? app(PersonalLinks::class) : null;
        $started = hrtime(true);
        $budget = max(0, (int) config('whatsapp.broadcast_run_seconds', self::RUN_SECONDS));

        foreach ($claimed as $i => $send) {
            if ($i > 0 && (hrtime(true) - $started) / 1e9 >= $budget) {
                // out of time: hand the rest back and let a fresh run carry on (never past the worker's timeout)
                $this->unlease(array_slice($claimed, $i));
                self::dispatch($this->numberId, $this->broadcastId, $this->template);

                return;
            }
            if (isset($blocked[$send->contact_phone])) {
                $this->finish($send, 'failed', [json_encode(['message' => 'The customer is blocked: nothing automatic is sent to them.', 'retryable' => false, 'http_status' => null, 'code' => 'contact-blocked'])], 'failed_at = now(), error = ?::jsonb', $counters);

                continue;
            }
            if (! $this->sendOne($adapter, $number, $send, $counters, $personal)) {
                $this->unlease(array_slice($claimed, $i + 1));

                return;
            }
        }

        if (count($claimed) === SendBroadcast::CHUNK) {
            self::dispatch($this->numberId, $this->broadcastId, $this->template); // the next batch, by a fresh job
        }
    }

    /**
     * @param  object{id: string, created_at: string, contact_phone: string}  $send
     * @return bool false when this run stops here (rate limit, or a provider error worth waiting for)
     */
    private function sendOne(WhatsAppProvider $adapter, WhatsAppNumber $number, object $send, BroadcastCounters $counters, ?PersonalLinks $personal = null): bool
    {
        // the number's throughput (#330: 80 a second, 1,000 for high throughput) and any pause after a throttle
        $limit = SendRate::messagesPerSecond($number);
        $key = 'whatsapp-mps:'.$number->id;
        $cooling = SendRate::coolingFor($number->id);

        if ($cooling > 0 || RateLimiter::tooManyAttempts($key, $limit)) {
            $this->unlease([$send]);
            $this->release(max(1, $cooling));

            return false;
        }

        // still queued? (a cancelled broadcast's sends are not): counts the attempt in the same statement, and clears the
        // last error, so a send with attempts and no error is one whose outcome was never written (failInDoubt)
        $row = DB::selectOne(
            "update whatsapp_broadcast_sends set attempts = attempts + 1, error = null where id = ? and created_at = ? and status = 'queued' returning attempts",
            [$send->id, $send->created_at],
        );
        if ($row === null) {
            return true;
        }
        RateLimiter::hit($key, 1);
        $attempts = (int) $row->attempts;

        try {
            $message = $personal === null ? $this->template
                : new TemplateMessage($this->template->name, $this->template->language, $personal->personalise($this->template->components, (string) $send->contact_phone));
            $result = $adapter->send(PhoneNumber::fromString($send->contact_phone), $message);
        } catch (ProviderRequestFailed $e) {
            if (! $e->retryable || $attempts >= self::MAX_SEND_ATTEMPTS) {
                $this->finish($send, 'failed', [json_encode($e->toArray())], 'failed_at = now(), error = ?::jsonb', $counters);

                return true;
            }

            // throttled: the whole number pauses (Retry-After when the provider says); a 5xx or timeout: this send backs off
            $wait = $e->throttled() ? SendRate::throttled($number->id, $e, $attempts) : min(60, 2 ** $attempts);
            DB::update(
                'update whatsapp_broadcast_sends set error = ?::jsonb, lease_until = now() + make_interval(secs => ?), updated_at = now() where id = ? and created_at = ?',
                [json_encode($e->toArray()), $wait, $send->id, $send->created_at],
            );
            $this->release($wait);

            return false;
        }

        $this->finish($send, 'sent', [$result->messageId], 'provider_message_id = ?, sent_at = now(), error = null', $counters);

        return true;
    }

    /**
     * Records where a send ended. Also from `cancelled`: a cancel that landed while the message was at the provider
     * doesn't undo it, and the counters follow what really happened.
     *
     * @param  object{id: string, created_at: string, contact_phone: string}  $send
     * @param  list<mixed>  $bindings  for $set
     */
    private function finish(object $send, string $status, array $bindings, string $set, BroadcastCounters $counters): void
    {
        $row = DB::selectOne(
            "update whatsapp_broadcast_sends set status = ?, {$set}, lease_until = null, updated_at = now()"
            ." where id = ? and created_at = ? and status in ('queued', 'cancelled') returning old.status as was",
            [$status, ...$bindings, $send->id, $send->created_at],
        );

        if ($row !== null) {
            $counters->move($this->broadcastId, (string) $row->was, $status);
        }
    }

    /**
     * Sends whose worker died while they were at the provider: attempted (attempts > 0), no outcome and no error written,
     * and their lease is over. The provider may have delivered them, so they are never sent again: failed, with a code
     * that says so. A send waiting for a retry has its error set; a send not yet tried has no attempts.
     */
    private function failInDoubt(BroadcastCounters $counters): void
    {
        $failed = DB::update(
            "update whatsapp_broadcast_sends set status = 'failed', failed_at = now(), lease_until = null, updated_at = now(), error = ?::jsonb"
            ." where broadcast_id = ? and status = 'queued' and attempts > 0 and error is null and lease_until < now()",
            [json_encode(['message' => 'The send stopped while the message was at WhatsApp; it is not sent again, so the customer never gets it twice.', 'retryable' => false, 'http_status' => null, 'code' => 'send-outcome-unknown']), $this->broadcastId],
        );
        $counters->move($this->broadcastId, 'queued', 'failed', $failed);
    }

    /**
     * Takes up to SendBroadcast::CHUNK queued sends nobody holds, oldest first, and leases them.
     *
     * @return list<object{id: string, created_at: string, contact_phone: string}>
     */
    private function claim(): array
    {
        /** @var list<object{id: string, created_at: string, contact_phone: string}> $rows */
        $rows = DB::select(
            'with c as (select id, created_at from whatsapp_broadcast_sends'
            ." where broadcast_id = ? and status = 'queued' and (lease_until is null or lease_until < now())"
            .' order by id limit ? for update skip locked)'
            .' update whatsapp_broadcast_sends t set lease_until = now() + make_interval(secs => ?) from c'
            .' where t.id = c.id and t.created_at = c.created_at returning t.id, t.created_at, t.contact_phone',
            [$this->broadcastId, SendBroadcast::CHUNK, self::LEASE_SECONDS],
        );
        usort($rows, fn (object $a, object $b): int => strcmp((string) $a->id, (string) $b->id));

        return $rows;
    }

    /** @param list<object{id: string, created_at: string, contact_phone: string}> $sends */
    private function unlease(array $sends): void
    {
        if ($sends === []) {
            return;
        }

        DB::update(
            "update whatsapp_broadcast_sends set lease_until = null where id = any(?::uuid[]) and status = 'queued'",
            ['{'.implode(',', array_map(fn (object $s): string => (string) $s->id, $sends)).'}'],
        );
    }
}
