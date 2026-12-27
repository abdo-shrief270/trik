<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Database\Kept;
use App\Support\Sharding\Shards;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Domain\Provider;
use Throwable;

/**
 * The short way in for what Meta sends most: customers' messages and statuses at Trik's own address, signed as they should be. The API's worker
 * (bin/frankenphp-worker.php) asks here before it builds a request, so a delivery costs its signature, one statement and
 * two looks at the queue, not a pass through every middleware. It does what WebhookController::meta() and AcceptWebhook do.
 *
 * **It only ever says yes.** take() is true once the delivery is stored. Everything else goes the usual way, which knows how to
 * refuse: a wrong signature, too many of them, a body that is too large, an account's news, several shards, the database being away.
 * A delivery that was stored here and is stored once more there (an answer that got lost) is dropped by whatsapp_inbound_keys, as Meta's own repeats are.
 *
 * It runs outside any request, in the worker's own application: it opens no workspace and leaves nothing behind.
 */
final class MetaIntake
{
    public const string PATH = '/webhooks/whatsapp/meta_cloud';

    public function __construct(private readonly ProviderRegistry $providers, private readonly Shards $shards) {}

    public function take(string $body, string $signature): bool
    {
        if (config('whatsapp.short_intake') !== true || ! $this->shards->isSingle() || strlen($body) > (int) config('trik.max_body_bytes.whatsapp_webhooks', 5_242_880)
            || ! $this->providers->webhooks(Provider::MetaCloud)->verify(['x-hub-signature-256' => $signature], $body, null)) {
            return false;
        }
        $payload = json_decode($body, true);
        $parts = is_array($payload) ? MetaDelivery::split($payload) : [];
        $deliveries = ['ids' => [], 'times' => [], 'numbers' => [], 'payloads' => [], 'statuses' => []];
        foreach ($parts as $number => $part) {
            if (str_starts_with((string) $number, 'waba:')) {
                return false; // a row for each workspace on the account
            }
            $deliveries['ids'][] = (string) Str::uuid7();
            $deliveries['times'][] = Carbon::now('UTC')->format('Y-m-d H:i:s.uP'); // the order the drain takes them in (WebhookEvent)
            $deliveries['numbers'][] = (string) $number;
            $deliveries['payloads'][] = json_encode($part, JSON_THROW_ON_ERROR);
            $deliveries['statuses'][] = DeliveryKind::statusesOnly($part) ? 'true' : 'false';
        }
        if ($parts === []) {
            return true; // nothing for anybody
        }
        if (DB::transactionLevel() !== 0) {
            return false;
        }

        $stored = Kept::select('select distinct workspace_id from whatsapp_webhook_accept(?::uuid[], ?::timestamptz[], ?::text[], ?::text[], ?::boolean[]) as workspace_id', array_map(Kept::array(...), array_values($deliveries)));
        foreach ($stored as $row) {
            try {
                Context::add('request_id', $deliveries['ids'][0]); // on the log lines of the job, as a request's id is
                ProcessWebhookEvents::wake((string) $row->workspace_id);
            } catch (Throwable $e) {
                report($e); // it is stored: `whatsapp:sweep` wakes the drain
            } finally {
                Context::flush();
            }
        }

        return true;
    }
}
