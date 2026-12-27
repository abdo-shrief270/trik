<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Encryption\UnreadableSecret;
use App\Support\Messaging\PersonalLinks;
use App\Support\Queue\CampaignQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\WhatsApp\Application\BroadcastCounters;
use Modules\WhatsApp\Application\CampaignHold;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Dispatcher\BroadcastHandover;
use Modules\WhatsApp\Application\Dispatcher\NumberPace;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * The drain itself (DrainBroadcast's rules: claim, lease, send within the number's rate, at most once), shared by
 * DrainBroadcast and ResumeBroadcastDrain (a drain the stall wake queues, unique per broadcast and slot). A run that
 * carries on (the next batch, out of time) always queues a plain DrainBroadcast.
 *
 * @property-read string $numberId
 * @property-read string $broadcastId
 * @property-read TemplateMessage $template
 */
trait DrainsBroadcastSends
{
    /** More than all drains, and the Go dispatcher when it was switched off, can have begun at a time. */
    private const int OLDEST = 2000;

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

        // disconnected: its sends wait, unclaimed, until it is connected again (the campaigns tick wakes them) or the sweep
        // gives them up; asking the provider without credentials would only put them in doubt one by one
        if ($number === null || $number->status !== 'active') {
            return;
        }

        $this->drain($number, $providers);
    }

    private function drain(WhatsAppNumber $number, ProviderRegistry $providers): void
    {
        try {
            $adapter = $providers->for($number->toConnected());
        } catch (UnreadableSecret $e) {
            // nothing of this broadcast can be sent: say why on each send, then fail the job once (middleware)
            BroadcastCounters::moving($this->broadcastId, 'queued', 'failed', fn (): int => DB::update(
                "update whatsapp_broadcast_sends set status = 'failed', failed_at = now(), lease_until = null, updated_at = now(), error = ?::jsonb where broadcast_id = ? and status = 'queued'",
                [json_encode(['message' => 'The number\'s credentials can no longer be read: connect it again.', 'retryable' => false, 'http_status' => null, 'code' => 'credentials-unreadable']), $this->broadcastId],
            ));

            throw $e;
        } catch (ProviderRequestFailed $e) {
            // the workspace is suspended (#423): its sends wait, unclaimed. The campaigns tick skips suspended workspaces
            // and wakes the broadcast once it is reactivated; the sweep fails what is still queued after 13 hours.
            if ($e->retryable) {
                $this->release(60);
            }

            return;
        }

        if (BroadcastHandover::takes($number)) {
            $wait = app(BroadcastHandover::class)->run($number, $this->broadcastId, $this->template);
            if ($wait !== null && str_starts_with((string) $this->job?->getQueue(), CampaignQueue::PREFIX)) { // switched on meanwhile
                DrainBroadcast::dispatch($this->numberId, $this->broadcastId, $this->template)->onQueue(BroadcastHandover::queue(true, $this->broadcastId))->delay($wait);
            } elseif ($wait !== null) {
                $this->release($wait);
            }

            return;
        }
        if (BroadcastHandover::wasPlanned($this->broadcastId)) {
            app(SendBroadcast::class)->resume($this->numberId, $this->broadcastId, $this->template); // switched off meanwhile
        }

        $this->failInDoubt();
        // personal tracked links (#128): only a campaign whose components carry a marker pays for it
        $personal = str_contains((string) json_encode($this->template->components), PersonalLinks::MARKER) ? app(PersonalLinks::class) : null;
        $queue = app(CampaignQueue::class);
        $started = hrtime(true);
        $alone = 0;
        $budget = max(0, (int) config('whatsapp.broadcast_run_seconds', DrainBroadcast::RUN_SECONDS));

        // a few at a time: what this run doesn't get to is free again, and a killed worker holds up no more than these
        for ($taken = 0; $taken < SendBroadcast::CHUNK; $taken += count($claimed)) {
            $claimed = $this->claim();
            // a customer blocked (#72) after the campaign was queued gets nothing: one query per claim
            $blocked = array_flip(app(BlockedNumbers::class)->blockedAmong(array_values(array_map(fn (object $s): string => (string) $s->contact_phone, $claimed))));

            foreach ($claimed as $i => $send) {
                if ($taken + $i > 0 && $queue->turnOver($started, $budget)) {
                    // out of time (never past the worker's timeout), or somebody else waits for this worker: hand the rest
                    // back and let a fresh run carry on
                    $this->unlease(array_slice($claimed, $i));
                    DrainBroadcast::dispatch($this->numberId, $this->broadcastId, $this->template);

                    return;
                }
                if (isset($blocked[$send->contact_phone])) {
                    $this->finish($send, 'failed', [json_encode(DrainBroadcast::BLOCKED)], 'failed_at = now(), error = ?::jsonb');

                    continue;
                }
                if (! $this->sendOne($adapter, $number, $send, $queue, $personal, $alone)) {
                    $this->unlease(array_slice($claimed, $i + 1));

                    return;
                }
            }
            if (count($claimed) < DrainBroadcast::CLAIM) {
                return; // nothing more to take
            }
        }

        DrainBroadcast::dispatch($this->numberId, $this->broadcastId, $this->template); // the next batch, by a fresh job
    }

    /**
     * @param  object{id: string, created_at: string, contact_phone: string, attempts: int, lease_until: string}  $send
     * @param  float|int  $alone  until then (hrtime) the number is known not to be shared with the Go dispatcher
     * @return bool false when this run stops here (rate limit, or a provider error worth waiting for)
     */
    private function sendOne(WhatsAppProvider $adapter, WhatsAppNumber $number, object $send, CampaignQueue $queue, ?PersonalLinks $personal, float|int &$alone): bool
    {
        // the number's throughput (#330: 80 a second, 1,000 for high throughput) and any pause after a throttle
        $limit = SendRate::messagesPerSecond($number);
        $key = 'whatsapp-mps:'.$number->id;
        // and the campaigns' hold while WhatsApp is failing
        $cooling = max(SendRate::throttledFor($number->id), CampaignHold::secondsFor($number->id));

        // a number the Go dispatcher sends from too has one clock for both (NumberPace), not the limiter in Redis; without
        // one, the question is asked once a second and not for every message
        $moment = $cooling > 0 || hrtime(true) < $alone ? null : NumberPace::take($number->id);
        if ($moment === null && $cooling === 0 && hrtime(true) >= $alone) {
            $alone = hrtime(true) + 1_000_000_000;
        }
        $cooling = max($cooling, $moment['cooling'] ?? 0);

        if ($cooling > 0 || ($moment === null && RateLimiter::tooManyAttempts($key, $limit))) {
            $this->unlease([$send]);
            $this->release(max(1, $cooling));

            return false;
        }
        SendRate::sleepUntil($moment);

        // still queued? (a cancelled broadcast's sends are not) and still this run's? counts the attempt in the same
        // statement, and clears the last error, so a send with attempts and no error is one whose outcome was never
        // written (failInDoubt)
        $row = DB::selectOne(
            "update whatsapp_broadcast_sends set attempts = attempts + 1, error = null where id = ? and created_at = ? and status = 'queued' and attempts = ? and lease_until = ?::timestamptz and lease_until > now() returning attempts",
            [$send->id, $send->created_at, $send->attempts, $send->lease_until],
        );
        if ($row === null) {
            return true;
        }
        if ($moment === null) {
            RateLimiter::hit($key, 1);
        }
        $attempts = (int) $row->attempts;
        $asked = hrtime(true);

        try {
            $message = $personal === null ? $this->template
                : new TemplateMessage($this->template->name, $this->template->language, $personal->personalise($this->template->components, (string) $send->contact_phone));
            $result = $adapter->send(PhoneNumber::fromString($send->contact_phone), $message, rowId: $send->id);
        } catch (ProviderRequestFailed $e) {
            if ($e->mayHaveArrived) {
                // no clear answer: the customer may have it, so it is never sent again (as services/internal/dispatch)
                $this->finish($send, 'failed', [json_encode(DrainBroadcast::IN_DOUBT)], 'failed_at = now(), error = ?::jsonb');
                CampaignHold::failed($number->id);

                return true;
            }
            $down = $e->retryable && ! $e->throttled() && ($e->httpStatus === null || $e->httpStatus >= 500);
            match (true) {
                $down => CampaignHold::failed($number->id),
                ! $e->throttled() => CampaignHold::answered($number->id),
                default => null,
            };
            if (! $e->retryable || $attempts >= DrainBroadcast::MAX_SEND_ATTEMPTS) {
                $this->finish($send, 'failed', [json_encode($e->toArray())], 'failed_at = now(), error = ?::jsonb');

                return true;
            }

            // throttled: the whole number pauses (Retry-After when the provider says); a 5xx or timeout: this send backs off
            $wait = $e->throttled() ? SendRate::throttled($number->id, $e, $attempts) : min(60, 2 ** $attempts);
            DB::update(
                'update whatsapp_broadcast_sends set error = ?::jsonb, lease_until = now() + make_interval(secs => ?), updated_at = now() where id = ? and created_at = ?',
                [json_encode($e->toArray()), $wait, $send->id, $send->created_at],
            );
            $this->release($wait + 1); // delays count in whole seconds: back after the lease, or this job finds nothing and ends

            return false;
        } finally {
            $queue->answered((hrtime(true) - $asked) / 1e9);
        }

        $this->finish($send, 'sent', [$result->messageId], 'provider_message_id = ?, sent_at = now(), error = null');
        CampaignHold::answered($number->id);

        return true;
    }

    /**
     * Records where a send ended. Also from `cancelled`: a cancel that landed while the message was at the provider
     * doesn't undo it, and the counters follow what really happened, in the same transaction: a worker killed right after
     * takes neither with it.
     *
     * @param  object{id: string, created_at: string, contact_phone: string}  $send
     * @param  list<mixed>  $bindings  for $set
     */
    private function finish(object $send, string $status, array $bindings, string $set): void
    {
        BroadcastCounters::together(function (BroadcastCounters $counters) use ($send, $status, $bindings, $set): void {
            $row = DB::selectOne(
                "update whatsapp_broadcast_sends set status = ?, {$set}, lease_until = null, updated_at = now()"
                ." where id = ? and created_at = ? and status in ('queued', 'cancelled') returning old.status as was",
                [$status, ...$bindings, $send->id, $send->created_at],
            );

            if ($row !== null) {
                $counters->move($this->broadcastId, (string) $row->was, $status);
            }
        });
    }

    /**
     * Sends whose worker died while they were at the provider: attempted (attempts > 0), no outcome and no error written,
     * and their lease is over. The provider may have delivered them, so they are never sent again: failed, with a code
     * that says so. A send waiting for a retry has its error set; a send not yet tried has no attempts. Looked for among the
     * oldest only, where a begun send always is: every run asks, and a campaign may have 100,000 waiting.
     */
    private function failInDoubt(): void
    {
        BroadcastCounters::moving($this->broadcastId, 'queued', 'failed', fn (): int => DB::update(
            "with oldest as (select id, created_at from whatsapp_broadcast_sends where broadcast_id = ? and status = 'queued' order by id limit ?)"
            ." update whatsapp_broadcast_sends s set status = 'failed', failed_at = now(), lease_until = null, updated_at = now(), error = ?::jsonb from oldest o"
            ." where s.id = o.id and s.created_at = o.created_at and s.status = 'queued' and s.attempts > 0 and s.error is null and s.lease_until < now()",
            [$this->broadcastId, self::OLDEST, json_encode(DrainBroadcast::IN_DOUBT)],
        ));
    }

    /**
     * Takes up to DrainBroadcast::CLAIM queued sends nobody holds, oldest first, and leases them. Never one in doubt:
     * its lease may have ended after failInDoubt() looked.
     *
     * @return list<object{id: string, created_at: string, contact_phone: string, attempts: int, lease_until: string}>
     */
    private function claim(): array
    {
        /** @var list<object{id: string, created_at: string, contact_phone: string, attempts: int, lease_until: string}> $rows */
        $rows = DB::select(
            'with c as (select id, created_at from whatsapp_broadcast_sends'
            ." where broadcast_id = ? and status = 'queued' and (lease_until is null or lease_until < now()) and not (attempts > 0 and error is null)"
            .' order by id limit ? for update skip locked)'
            .' update whatsapp_broadcast_sends t set lease_until = now() + make_interval(secs => ?) from c'
            .' where t.id = c.id and t.created_at = c.created_at returning t.id, t.created_at, t.contact_phone, t.attempts, t.lease_until',
            [$this->broadcastId, DrainBroadcast::CLAIM, DrainBroadcast::LEASE_SECONDS],
        );
        usort($rows, fn (object $a, object $b): int => strcmp((string) $a->id, (string) $b->id));

        return $rows;
    }

    /**
     * Hands sends back (lease cleared), if they are still this run's: after a hang somebody else may have begun one, and
     * without its lease that outcome could not be written. Bounded by their created_at range as well as their ids: the table is
     * partitioned by month on created_at, so only the partitions they live in are touched (by id alone every partition's
     * index is probed).
     *
     * @param  list<object{id: string, created_at: string, contact_phone: string, lease_until: string}>  $sends  of one claim
     */
    private function unlease(array $sends): void
    {
        if ($sends === []) {
            return;
        }
        $times = array_map(fn (object $s): int => Carbon::parse((string) $s->created_at)->getTimestamp(), $sends);

        DB::update(
            "update whatsapp_broadcast_sends set lease_until = null where id = any(?::uuid[]) and created_at >= to_timestamp(?) and created_at < to_timestamp(?) and status = 'queued' and lease_until = ?::timestamptz",
            ['{'.implode(',', array_map(fn (object $s): string => (string) $s->id, $sends)).'}', min($times), max($times) + 1, $sends[0]->lease_until],
        );
    }
}
