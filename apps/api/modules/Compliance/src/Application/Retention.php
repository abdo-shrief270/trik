<?php

declare(strict_types=1);

namespace Modules\Compliance\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Compliance\Infrastructure\Models\RetentionSettings;
use Modules\Workspaces\Application\AuditLog;

/**
 * Retention settings and the purge (#294). A workspace chooses how long it keeps, in days (null = as long as the
 * workspace exists, the default):
 *  - conversations: WhatsApp conversation messages, the team's internal notes, and the last-message preview of
 *    conversations quiet since then (the conversation itself stays, with its assignment and status);
 *  - media: pictures, videos, voice notes, documents and stickers in messages (the message stays, marked expired);
 *  - logs: campaign sends (the campaign's totals stay), finished automation runs and their steps, raw store
 *    deliveries and outbound store webhooks, the assignment timeline.
 *
 * Never purged, whatever the settings (the seller's books, legal obligations and proof): orders and their items,
 * amounts and timelines, invoices, payments and deposits (and their proofs), subscriptions and usage, message costs,
 * contacts and their consent records (opt-in and opt-out proof), the audit logs, and privacy requests themselves.
 *
 * The purge runs inside the workspace (row-level security) on its shard, in batches of `compliance.retention.batch`
 * rows, at most `max_batches` per table per run: a backlog shrinks run after run, never in one long transaction.
 */
final class Retention
{
    public const array KINDS = ['conversations', 'media', 'logs'];

    /** Message types whose content is a file at the provider. */
    public const array MEDIA_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLog $audit) {}

    /** @return array<string, mixed> */
    public function get(): array
    {
        $row = RetentionSettings::query()->first();
        $days = fn (string $kind): ?int => $row?->getAttribute($kind.'_days') === null ? null : (int) $row->getAttribute($kind.'_days');

        return [
            'conversations_days' => $days('conversations'),
            'media_days' => $days('media'),
            'logs_days' => $days('logs'),
            'limits' => ['min_days' => (array) config('compliance.retention.min_days'), 'max_days' => (int) config('compliance.retention.max_days', 3650)],
            'never_purged' => ['orders', 'invoices', 'payments', 'deposits', 'subscriptions', 'message_costs', 'contacts', 'consents', 'audit_logs', 'privacy_requests'],
            'updated_at' => $row?->updated_at?->toIso8601String(),
            'last_run_at' => $row?->last_run_at?->toIso8601String(),
            'last_result' => $row?->last_result === null ? null : (object) $row->last_result,
        ];
    }

    /**
     * @param  array{conversations_days?: int|null, media_days?: int|null, logs_days?: int|null}  $changes
     * @return array<string, mixed>
     */
    public function update(array $changes, string $actorId): array
    {
        $errors = [];
        $max = (int) config('compliance.retention.max_days', 3650);
        foreach (self::KINDS as $kind) {
            $value = $changes[$kind.'_days'] ?? null;
            $min = (int) (config('compliance.retention.min_days.'.$kind) ?? 7);
            if ($value !== null && ($value < $min || $value > $max)) {
                $errors[$kind.'_days'] = ["Between {$min} and {$max} days, or null to keep everything."];
            }
        }
        if ($errors !== []) {
            throw Problem::invalid($errors);
        }

        DB::transaction(function () use ($changes, $actorId): void {
            $row = RetentionSettings::query()->lockForUpdate()->first() ?? new RetentionSettings;
            $before = ['conversations_days' => $row->conversations_days, 'media_days' => $row->media_days, 'logs_days' => $row->logs_days];
            $row->fill([...$changes, 'updated_by' => $actorId]);
            if (! $row->isDirty(array_keys($changes)) && $row->exists) {
                return;
            }
            $row->save();
            $after = ['conversations_days' => $row->conversations_days, 'media_days' => $row->media_days, 'logs_days' => $row->logs_days];
            $this->audit->workspace($this->tenant->require(), 'compliance.retention_changed', $actorId, data: [
                'from' => array_diff_assoc($before, $after), 'to' => array_diff_assoc($after, $before),
            ]);
        });

        return $this->get();
    }

    /**
     * One bounded run for the active workspace. Returns rows purged (or marked expired) per table.
     *
     * @return array<string, int>
     */
    public function purge(): array
    {
        $row = RetentionSettings::query()->first();
        if ($row === null) {
            return [];
        }
        $ws = $this->tenant->require();
        $result = [];
        $cut = fn (?int $days): ?string => $days === null ? null : now()->subDays($days)->toIso8601String();

        if (($before = $cut($row->conversations_days)) !== null) {
            $result['messages'] = $this->batched('whatsapp_messages', 'workspace_id = ?::uuid and created_at < ?::timestamptz', [$ws, $before], partitioned: true);
            $result['notes'] = $this->batched('inbox_notes', 'workspace_id = ?::uuid and created_at < ?::timestamptz', [$ws, $before]);
            $result['previews'] = $this->batched('inbox_conversations', 'workspace_id = ?::uuid and last_message_at < ?::timestamptz and last_message_preview is not null', [$ws, $before],
                set: 'last_message_preview = null');
            // the AI agent's copies of the conversation (WP22): what the customer wrote and the replies (the answer rows
            // stay for the results page), hand-off summaries, voice note transcripts
            $result['ai_answers'] = $this->batched('ai_answers', 'workspace_id = ?::uuid and created_at < ?::timestamptz and (customer_text is not null or reply is not null or corrected_text is not null)',
                [$ws, $before], set: 'customer_text = null, reply = null, corrected_text = null');
            $result['ai_summaries'] = $this->batched('ai_conversations', 'workspace_id = ?::uuid and changed_at < ?::timestamptz and summary is not null', [$ws, $before],
                set: 'summary = null', key: 'conversation_id');
            $result['ai_transcripts'] = $this->batched('ai_transcripts', 'workspace_id = ?::uuid and created_at < ?::timestamptz', [$ws, $before], key: 'message_id');
        }
        if (($before = $cut($row->media_days)) !== null) {
            $types = "'".implode("','", self::MEDIA_TYPES)."'";
            $result['media'] = $this->batched('whatsapp_messages', "workspace_id = ?::uuid and created_at < ?::timestamptz and type in ({$types}) and not jsonb_exists(body, 'expired')", [$ws, $before],
                partitioned: true, set: "body = jsonb_build_object('type', type, 'expired', true)");
        }
        if (($before = $cut($row->logs_days)) !== null) {
            $result['campaign_sends'] = $this->batched('whatsapp_broadcast_sends', "workspace_id = ?::uuid and created_at < ?::timestamptz and status <> 'queued'", [$ws, $before], partitioned: true);
            $result['automation_runs'] = $this->batched('automations_runs', "workspace_id = ?::uuid and finished_at < ?::timestamptz and status in ('completed', 'exited', 'failed')", [$ws, $before]);
            $result['store_deliveries'] = $this->batched('commerce_webhook_events', 'workspace_id = ?::uuid and processed_at < ?::timestamptz', [$ws, $before]);
            $result['outbound_webhooks'] = $this->batched('commerce_webhook_deliveries', "workspace_id = ?::uuid and created_at < ?::timestamptz and status <> 'pending'", [$ws, $before]);
            $result['assignment_events'] = $this->batched('team_assignment_events', 'workspace_id = ?::uuid and created_at < ?::timestamptz', [$ws, $before]);
            $result['ai_actions'] = $this->batched('ai_actions', 'workspace_id = ?::uuid and created_at < ?::timestamptz', [$ws, $before]);
        }

        RetentionSettings::query()->whereKey($ws)->update(['last_run_at' => now(), 'last_result' => json_encode($result, JSON_THROW_ON_ERROR)]);

        return $result;
    }

    /**
     * Deletes (or, with `$set`, updates) the rows matching `$where`, `batch` at a time, at most `max_batches` batches.
     * Partitioned tables are keyed by (id, created_at).
     *
     * @param  list<mixed>  $bindings
     */
    private function batched(string $table, string $where, array $bindings, bool $partitioned = false, ?string $set = null, string $key = 'id'): int
    {
        $batch = max(100, (int) config('compliance.retention.batch', 5000));
        $max = max(1, (int) config('compliance.retention.max_batches', 20));
        $pick = 'select '.($partitioned ? 'id, created_at' : $key)." from {$table} where {$where} limit {$batch}";
        $key = $partitioned ? '(id, created_at)' : $key;
        $sql = $set === null
            ? "delete from {$table} where {$key} in ({$pick})"
            : "update {$table} set {$set} where {$key} in ({$pick})";

        $total = 0;
        for ($i = 0; $i < $max; $i++) {
            $n = $set === null ? DB::delete($sql, $bindings) : DB::update($sql, $bindings);
            $total += $n;
            if ($n < $batch) {
                break;
            }
        }

        return $total;
    }
}
