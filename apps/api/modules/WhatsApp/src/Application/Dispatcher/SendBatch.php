<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Dispatcher;

use Illuminate\Support\Str;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;

/**
 * The records of trik.whatsapp.sends (packages/contracts/events/whatsapp.send_batch.v1.schema.json): leased sends of one
 * broadcast with the template to send. No phone number and no credential: the dispatcher gets both from the database.
 *
 * @phpstan-type Leased object{id: string, created_at: string, contact_phone: string}
 */
final class SendBatch
{
    public const string SCHEMA = 'whatsapp.send_batch.v1';

    public const string TOPIC = 'whatsapp.sends';

    public const int SENDS = 200;

    /** Redpanda takes batches of 1 MiB: personal components of long templates may need more than one record. */
    private const int MAX_BYTES = 400_000;

    /**
     * @param  list<Leased>  $sends  all of the claim that wrote $lease
     * @param  (callable(string): list<array<string, mixed>>)|null  $components  a customer's own components, by phone
     * @return list<array{key: string, value: array<string, mixed>, sends: list<Leased>, bytes: int}>
     */
    public static function records(string $workspaceId, int $shard, string $numberId, string $broadcastId, string $lease, TemplateMessage $template, array $sends, ?callable $components = null): array
    {
        $shared = array_filter(['name' => $template->name, 'language' => ['code' => $template->language], 'components' => $template->components]);
        $overhead = strlen((string) json_encode($shared, JSON_UNESCAPED_UNICODE)) + 1000;
        $records = [];
        /** @var list<Leased> $rows */
        $rows = [];
        $items = [];
        $bytes = $overhead;
        $close = function () use (&$records, &$rows, &$items, &$bytes, $overhead, $workspaceId, $shard, $numberId, $broadcastId, $lease, $shared): void {
            if ($rows === []) {
                return;
            }
            $times = array_map(fn (object $s): string => $s->created_at, $rows); // one format, UTC: they sort as text
            $records[] = ['key' => $numberId, 'sends' => $rows, 'bytes' => $bytes, 'value' => [
                'event_id' => (string) Str::uuid7(),
                'schema' => self::SCHEMA,
                'occurred_at' => now()->utc()->format('Y-m-d\TH:i:s.up'),
                'workspace_id' => $workspaceId,
                'data' => ['shard' => $shard, 'number_id' => $numberId, 'broadcast_id' => $broadcastId, 'lease' => $lease,
                    'created_from' => min($times), 'created_to' => max($times), 'template' => $shared, 'sends' => $items],
            ]];
            [$rows, $items, $bytes] = [[], [], $overhead];
        };
        foreach ($sends as $send) {
            $item = ['id' => $send->id];
            if ($components !== null) {
                $item['components'] = $components($send->contact_phone);
            }
            $size = $components === null ? 50 : strlen((string) json_encode($item, JSON_UNESCAPED_UNICODE)) + 1;
            if (count($rows) === self::SENDS || ($rows !== [] && $bytes + $size > self::MAX_BYTES)) {
                $close();
            }
            $rows[] = $send;
            $items[] = $item;
            $bytes += $size;
        }
        $close();

        return $records;
    }
}
