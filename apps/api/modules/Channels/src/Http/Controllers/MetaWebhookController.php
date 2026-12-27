<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Queue\StoredJobs;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Channels\Application\Jobs\ProcessMetaEvent;
use Modules\Channels\Application\MetaRouting;
use Modules\Channels\Infrastructure\Models\MetaEvent;

/**
 * Meta's webhook for Messenger and Instagram (#81, #82, #274): one app-level URL, GET for the subscription handshake,
 * POST signed with the app secret (X-Hub-Signature-256 over the raw body; anything else is 401 before it is read).
 * Each entry is routed to its account's workspace by the Page or Instagram account id (channels_account_route, ids
 * only), stored there and processed on the queue; entries for accounts Trik doesn't know are dropped. Answers 200 at
 * once (Meta retries anything else, and turns the webhook off after too many failures).
 */
final class MetaWebhookController
{
    public const int FAILURES_PER_MINUTE = 60;

    public const int MAX_ENTRIES = 200;

    public function __construct(private readonly MetaRouting $routing, private readonly TenantContext $tenant, private readonly StoredJobs $jobs) {}

    public function verify(Request $request): Response
    {
        $token = (string) config('channels.meta.webhook_verify_token', '');
        if ($request->query('hub_mode') === 'subscribe' && $token !== '' && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request): JsonResponse
    {
        $key = 'webhook-failures:meta-messaging:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::FAILURES_PER_MINUTE)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many invalid webhook deliveries.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        $secret = (string) config('channels.meta.app_secret', '');
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        if ($secret === '' || $signature === '' || ! hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            RateLimiter::hit($key, 60);

            throw Problem::make(401, 'invalid-signature', 'Invalid signature.');
        }

        $payload = json_decode($request->getContent(), true);
        $object = is_array($payload) ? ($payload['object'] ?? null) : null;
        $kind = match ($object) {
            'page' => 'messenger',
            'instagram' => 'instagram',
            default => null,
        };
        if ($kind === null || ! is_array($payload['entry'] ?? null)) {
            return response()->json(['ok' => true]);
        }

        foreach (array_slice(array_values(array_filter($payload['entry'], 'is_array')), 0, self::MAX_ENTRIES) as $entry) {
            $id = is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : '';
            $route = preg_match('/^\d{1,40}$/', $id) === 1 ? $this->routing->route($kind, $id) : null;
            if ($route === null) {
                continue;
            }
            $this->tenant->run($route['workspace_id'], function () use ($route, $object, $entry): void {
                DB::transaction(function () use ($route, $object, $entry): void {
                    $event = MetaEvent::query()->create(['account_id' => $route['account_id'], 'payload' => ['object' => $object, 'entry' => $entry], 'status' => 'pending', 'created_at' => now()]);
                    $this->jobs->dispatch(new ProcessMetaEvent($event->id, $route['workspace_id']));
                });
            });
        }

        return response()->json(['ok' => true]);
    }
}
