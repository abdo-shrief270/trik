<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardRouter;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Modules\WhatsApp\Domain\Direction;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * System Lab numbers (ADR 0014), for the Platform module. Call inside the sandbox workspace's tenant context.
 * A lab number is a real number on the `lab` provider: its webhooks go through the real intake, its sends never leave.
 */
final class LabNumbers
{
    public function __construct(private readonly ConnectNumber $connect, private readonly ProviderRegistry $providers, private readonly NumberTemplates $templates) {}

    /** @return array{id: string, secret: string, display_phone_number: string|null} */
    public function create(): array
    {
        $number = $this->connect->handle(Provider::Lab, 'lab-'.Str::lower(Str::random(16)), [], 'lab-waba');

        return ['id' => $number->id, 'secret' => (string) $number->webhookSecret(), 'display_phone_number' => $number->display_phone_number];
    }

    /**
     * A template the lab provider approves on the spot (the real one reviews for hours), for the demo dataset and the Lab.
     *
     * @param  list<array<string, mixed>>  $components
     */
    public function approveTemplate(string $numberId, string $name, string $language, string $category, array $components): void
    {
        $number = WhatsAppNumber::query()->findOrFail($numberId);
        if ($number->provider !== Provider::Lab) {
            throw new \InvalidArgumentException('Not a lab number: only the lab provider approves templates on the spot.');
        }
        $this->providers->for($number->toConnected())->createTemplate($name, $language, $category, $components);
        $this->templates->forget($number);
    }

    /**
     * The delivery that carried a message or status id, and what it became.
     *
     * @return array{stored_at: string|null, processed_at: string|null, attempts: int, last_error: string|null, message: array{id: string, direction: string, status: string, type: string, contact_phone: string}|null}
     */
    public function trace(string $numberId, string $providerMessageId, string $kind, DateTimeInterface $since): array
    {
        $key = $kind === 'status' ? 'statuses' : 'messages';
        $needle = ['entry' => [['changes' => [['value' => [$key => [['id' => $providerMessageId]]]]]]]];
        $event = WebhookEvent::query()
            ->where('number_id', $numberId)
            ->where('created_at', '>=', $since)
            ->whereRaw('payload @> ?::jsonb', [json_encode($needle, JSON_THROW_ON_ERROR)])
            ->orderBy('created_at')
            ->first();

        $message = Message::query()->where('number_id', $numberId)->where('provider_message_id', $providerMessageId)->first();

        return [
            'stored_at' => $event?->created_at?->toIso8601String(),
            'processed_at' => $event?->processed_at?->toIso8601String(),
            'attempts' => (int) ($event->attempts ?? 0),
            'last_error' => $event?->last_error,
            'message' => $message === null ? null : [
                'id' => $message->id,
                'direction' => $message->direction->value,
                'status' => $message->status->value,
                'type' => $message->type,
                'contact_phone' => $message->contact_phone,
            ],
        ];
    }

    /**
     * Deliveries to a lab number since a time: how many were stored and processed, and the first stored and last
     * processed times (for drain throughput). Uses the partial "pending" index for the pending count.
     *
     * @return array{stored: int, processed: int, pending: int, first_stored_at: string|null, last_processed_at: string|null}
     */
    public function deliveryStats(string $numberId, DateTimeInterface $since): array
    {
        $row = WebhookEvent::query()
            ->where('number_id', $numberId)
            ->where('created_at', '>=', $since)
            ->selectRaw('count(*) as stored, count(processed_at) as processed, min(created_at) as first_stored_at, max(processed_at) as last_processed_at')
            ->toBase()
            ->first();

        $stored = (int) ($row->stored ?? 0);
        $processed = (int) ($row->processed ?? 0);

        return [
            'stored' => $stored,
            'processed' => $processed,
            'pending' => $stored - $processed,
            'first_stored_at' => isset($row->first_stored_at) ? (string) $row->first_stored_at : null,
            'last_processed_at' => isset($row->last_processed_at) ? (string) $row->last_processed_at : null,
        ];
    }

    /**
     * Deliveries waiting to be processed in every **real** (non-sandbox) workspace: the load runs' guard rail and Trik
     * HQ's overview. Counts only, from each shard's admin_webhook_backlog() (ADR 0013, 0015) as the app's own role: the
     * API and the workers have no owner credentials in production, only the scheduler and migrations do.
     */
    public static function realBacklog(): int
    {
        $waiting = [];
        foreach (app(ShardRouter::class)->all(fn (Connection $db): array => $db->select('select workspace_id, pending + parked as n from admin_webhook_backlog()')) as $r) {
            $waiting[(string) $r->workspace_id] = ($waiting[(string) $r->workspace_id] ?? 0) + (int) $r->n;
        }
        if ($waiting === []) {
            return 0;
        }
        $real = Catalog::table('workspaces')->whereIn('id', array_keys($waiting))->where('sandbox', false)->pluck('id')->all();

        return array_sum(array_intersect_key($waiting, array_flip(array_map('strval', $real))));
    }

    /**
     * The latest message Trik sent to a contact from a lab number (e.g. the confirmation template), for journeys.
     *
     * @return array{id: string, provider_message_id: string, contact_phone: string, type: string, status: string, payloads: list<string>}|null
     */
    public function lastOutbound(string $numberId, DateTimeInterface $since, ?string $contactPhone = null): ?array
    {
        $m = Message::query()->where('number_id', $numberId)->where('direction', Direction::Outbound)
            ->whereNotNull('provider_message_id')->where('created_at', '>=', $since)
            ->when($contactPhone !== null, fn ($q) => $q->where('contact_phone', $contactPhone))
            ->orderByDesc('created_at')->first();

        if ($m === null) {
            return null;
        }

        // the quick-reply payloads Trik set on a template's buttons, and the ids of an interactive message's buttons
        // (what WhatsApp echoes back when one is tapped)
        $payloads = [];
        $body = $m->body;
        array_walk_recursive($body, function (mixed $v, int|string $k) use (&$payloads): void {
            if (is_string($v) && ($k === 'payload' || ($k === 'id' && str_starts_with($v, 'trik:')))) {
                $payloads[] = $v;
            }
        });

        return [
            'id' => $m->id, 'provider_message_id' => (string) $m->provider_message_id, 'contact_phone' => $m->contact_phone,
            'type' => $m->type, 'status' => $m->status->value, 'payloads' => $payloads,
        ];
    }
}
