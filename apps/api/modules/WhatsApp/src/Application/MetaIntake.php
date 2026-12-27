<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Database\Kept;
use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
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
 * refuse: a wrong signature, too many of them, a body that is too large, an account's news, the database being away.
 * A delivery that was stored here and is stored once more there (an answer that got lost) is dropped by whatsapp_inbound_keys, as Meta's own repeats are.
 *
 * It runs outside any request, in the worker's own application: it opens no workspace and leaves nothing behind.
 */
final class MetaIntake
{
    public const string PATH = '/webhooks/whatsapp/meta_cloud';

    public function __construct(private readonly ProviderRegistry $providers, private readonly ShardRouter $router) {}

    /** Bytes of a body, as LimitRequestSize has it. */
    public static function largest(): int
    {
        return (int) config('trik.max_body_bytes.whatsapp_webhooks', 5_242_880);
    }

    public function take(string $body, string $signature): bool
    {
        if (config('whatsapp.short_intake') !== true || strlen($body) > self::largest()
            || ! $this->providers->webhooks(Provider::MetaCloud)->verify(['x-hub-signature-256' => $signature], $body, null)) {
            return false;
        }
        $payload = json_decode($body, true);
        $parts = is_array($payload) ? MetaDelivery::split($payload) : [];
        if (array_any(array_keys($parts), fn (int|string $number): bool => str_starts_with((string) $number, 'waba:'))) {
            return false; // a row for each workspace on the account
        }

        foreach ($parts as $number => $part) {
            $id = (string) Str::uuid7();
            $workspace = $this->store((string) $number, [
                $id,
                Carbon::now('UTC')->format('Y-m-d H:i:s.uP'), // the drain takes them in this order (WebhookEvent)
                (string) $number,
                json_encode($part, JSON_THROW_ON_ERROR),
                DeliveryKind::statusesOnly($part),
            ]);
            if ($workspace === null) {
                continue; // nobody's here
            }
            try {
                Context::add('request_id', $id); // on the log lines of the job, as a request's id is
                ProcessWebhookEvents::wake($workspace);
            } catch (Throwable $e) {
                report($e); // it is stored: `whatsapp:sweep` wakes the drain
            } finally {
                Context::flush();
            }
        }

        return true;
    }

    /**
     * @param  array{string, string, string, string, bool}  $delivery
     * @return string|null the number's workspace, on whichever shard it is
     */
    private function store(string $number, array $delivery): ?string
    {
        $found = $this->router->first('whatsapp.external:'.Provider::MetaCloud->value.':'.$number,
            fn (Connection $db): mixed => Kept::select('select whatsapp_webhook_accept(?, ?, ?, ?, ?) as workspace', $delivery, $db)[0]->workspace ?? null);

        return is_string($found) ? $found : null;
    }
}
