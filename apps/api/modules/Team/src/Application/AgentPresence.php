<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\Channels;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Application\Jobs\ReleaseAgent;
use Modules\Team\Domain\AgentStatus;
use Modules\Team\Infrastructure\Models\Agent;
use Modules\Team\Infrastructure\Models\TeamSettings;

/**
 * Agents' status (#86): set by hand (online, away, offline), and automatically: no heartbeat for the workspace's
 * auto-away minutes (default 10) makes an online agent away; an agent away on their own comes back online with the
 * next heartbeat; an hour more without one makes them offline. Every change goes to the inbox in real time
 * (`agent.status_changed`, with their open conversations and capacity); going offline can send their conversations back to the queue (a setting).
 * Coming online, or a capacity or shift change, sweeps the conversations already waiting (Assigner::sweepSoon).
 */
final class AgentPresence
{
    /** An agent away automatically goes offline after this much more silence. */
    public const int AUTO_OFFLINE_MINUTES = 60;

    public function __construct(private readonly TenantContext $tenant, private readonly Realtime $realtime, private readonly ConversationRouting $conversations) {}

    public function find(string $userId): Agent
    {
        return Agent::query()->find($userId) ?? new Agent(['user_id' => $userId]);
    }

    /** @param string $source manual|auto */
    public function setStatus(string $userId, AgentStatus $status, string $source = 'manual'): Agent
    {
        return DB::transaction(function () use ($userId, $status, $source): Agent {
            $agent = Agent::query()->whereKey($userId)->lockForUpdate()->first() ?? new Agent(['user_id' => $userId]);
            $changed = ! $agent->exists || $agent->status !== $status;
            $agent->status = $status;
            $agent->status_source = $source;
            if ($changed) {
                $agent->status_changed_at = now();
            }
            if ($source === 'manual' && $status === AgentStatus::Online) {
                $agent->last_seen_at = now(); // the auto-away clock starts now
            }
            $agent->save();

            if ($changed) {
                $this->announce($agent);
                if ($status === AgentStatus::Offline && TeamSettings::current()->reassign_offline) {
                    ReleaseAgent::dispatch($userId)->afterCommit();
                }
                if ($status === AgentStatus::Online) {
                    Assigner::sweepSoon($this->tenant->require()); // the conversations already waiting (#544)
                }
            }

            return $agent;
        });
    }

    /**
     * The scheduler: an online agent silent for `$silentMinutes` becomes away, an agent away on their own becomes
     * offline. Checked again under the row's lock (a heartbeat may have arrived since the sweep read it).
     */
    public function expire(string $userId, AgentStatus $to, int $silentMinutes): bool
    {
        return DB::transaction(function () use ($userId, $to, $silentMinutes): bool {
            $agent = Agent::query()->whereKey($userId)->lockForUpdate()->first();
            $seen = $agent === null ? null : ($agent->last_seen_at ?? $agent->status_changed_at);
            $from = $to === AgentStatus::Away ? AgentStatus::Online : AgentStatus::Away;
            if ($agent === null || $agent->status !== $from || ($to === AgentStatus::Offline && $agent->status_source !== 'auto')
                || ($seen !== null && $seen->gt(now()->subMinutes($silentMinutes)))) {
                return false;
            }
            $this->setStatus($userId, $to, 'auto');

            return true;
        });
    }

    /** The app is open: seen now; back online if they were away only because they went quiet. */
    public function heartbeat(string $userId): Agent
    {
        $agent = $this->find($userId);
        if ($agent->exists && $agent->status === AgentStatus::Away && $agent->status_source === 'auto') {
            $agent = $this->setStatus($userId, AgentStatus::Online, 'auto');
        }
        Agent::query()->whereKey($userId)->update(['last_seen_at' => now()]);
        $agent->last_seen_at = now();

        return $agent;
    }

    /**
     * Capacity and shift, set by an owner or admin.
     *
     * @param  array{capacity?: int|null, shift?: array<string, mixed>|null}  $changes
     */
    public function configure(string $userId, array $changes): Agent
    {
        $agent = $this->find($userId);
        $agent->fill($changes);
        $room = $agent->isDirty(['capacity', 'shift']);
        $agent->save();
        if ($room) {
            Assigner::sweepSoon($this->tenant->require()); // more room, or on shift now: the waiting conversations (#544)
        }

        return $agent;
    }

    private function announce(Agent $agent): void
    {
        $message = [[
            'channel' => Channels::inbox($this->tenant->require()),
            'data' => [
                'type' => 'agent.status_changed',
                'user_id' => $agent->user_id,
                'status' => $agent->status->value,
                'source' => $agent->status_source,
                'at' => ($agent->status_changed_at ?? now())->toIso8601String(),
                // the load, so the team panel updates without asking (capacity: theirs or the workspace's default)
                'open_count' => $this->conversations->openLoad([$agent->user_id])[$agent->user_id] ?? 0,
                'capacity' => Assigner::capacity($agent, TeamSettings::current()),
            ],
        ]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }
}
