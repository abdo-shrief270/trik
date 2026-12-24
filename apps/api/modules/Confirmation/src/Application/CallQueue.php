<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Confirmation\Domain\CallOutcome;
use Modules\Confirmation\Domain\CallPriority;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderStatus;
use Modules\Team\Application\TeamDirectory;
use Modules\Team\Application\WorkingHours;
use Modules\Workspaces\Application\AuditLog;

/**
 * The agents' call queue (#193): every order that needs a person ("needs a call") is a call, highest priority first
 * (`CallPriority`), and one agent at a time works it:
 *  - a claim lasts 10 minutes and an agent holds one call at a time; taking the next call locks the row
 *    (`for update skip locked`), so two agents never get the same customer;
 *  - dialling hands out the number as a `tel:` link only to the agent holding the call (the way people without
 *    `contacts.pii.view` call a hidden number), logged on the order and, for them, in the audit log;
 *  - each outcome is an attempt on the order's ladder; confirmed / cancelled settle the order through Orders.
 * Calls are due at the next opening time when working hours are set (#544). Everything runs in the active workspace.
 */
final class CallQueue
{
    public const int CLAIM_MINUTES = 10;

    public const int MAX_CALLBACK_DAYS = 14;

    /** CallPriority in SQL (a test checks both agree). */
    public const string PRIORITY_SQL = '(least(order_total / 10000, 50) + least(greatest(coalesce(risk_score, 0), 0), 100) / 2'
        .' + least(floor(greatest(extract(epoch from (statement_timestamp() - queued_at)), 0) / 600)::int, 50)'
        ." + case when last_outcome = 'call_back' and due_at <= statement_timestamp() then 100 else 0 end)";

    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly Attempts $attempts,
        private readonly TenantContext $tenant,
        private readonly Realtime $realtime,
        private readonly AuditLog $audit,
    ) {}

    public function enabled(): bool
    {
        return EnsureFeatureEnabled::enabled('call_queue', $this->tenant->id());
    }

    /** An order needs a person: it joins the queue (or its open call takes the newer reason). */
    public function enqueue(OrderSnapshot $order, string $reason): ?Call
    {
        if (! $this->enabled() || ! $order->status->isPendingConfirmation()) {
            return null;
        }

        return DB::transaction(function () use ($order, $reason): Call {
            $call = Call::query()->where('order_id', $order->id)->lockForUpdate()->first();
            if ($call !== null && $call->status !== 'done') {
                $call->fill(['reason' => $reason, 'risk_score' => $order->riskScore, 'order_total' => $order->total])->save();

                return $call;
            }
            $call ??= new Call(['order_id' => $order->id]);
            $call->fill([
                'status' => 'queued', 'reason' => $reason, 'order_total' => $order->total, 'risk_score' => $order->riskScore,
                'queued_at' => now(), 'due_at' => $this->nextOpening(now()), 'claimed_by' => null, 'claimed_until' => null,
                'attempts' => 0, 'last_outcome' => null, 'callback_at' => null, 'closed_at' => null,
            ])->save();
            $this->attempts->log($order->id, 'call', 'queued', ['call_id' => $call->id, 'outcome' => $reason]);
            $this->changed($call);

            return $call;
        });
    }

    /** The order was settled (or no longer needs a call): its call leaves the queue. */
    public function close(string $orderId, string $outcome = 'settled'): void
    {
        DB::transaction(function () use ($orderId, $outcome): void {
            $call = Call::query()->where('order_id', $orderId)->where('status', '!=', 'done')->lockForUpdate()->first();
            if ($call !== null) {
                $call->fill(['status' => 'done', 'closed_at' => now(), 'claimed_by' => null, 'claimed_until' => null, 'last_outcome' => $call->last_outcome ?? $outcome])->save();
                $this->changed($call);
            }
        });
    }

    /** May this person work the queue? When the settings name a team, only its members (and the settings' managers). */
    public function assertMayWork(string $userId): void
    {
        $teamId = ConfirmationSettings::current()->section('calls')['team_id'] ?? null;
        if (! is_string($teamId) || Gate::allows('confirmation.settings.manage') || app(TeamDirectory::class)->isMember($teamId, $userId)) {
            return;
        }
        throw Problem::forbidden('not-in-call-team', 'The call queue is worked by another team.');
    }

    /** Does this order have a call waiting (or in someone's hands)? */
    public function isOpen(string $orderId): bool
    {
        return Call::query()->where('order_id', $orderId)->where('status', '!=', 'done')->exists();
    }

    /**
     * @param  'due'|'all'|'mine'  $scope
     * @param  list<string>  $reasons  only the calls with one of these reasons (none: every call)
     * @return array{calls: list<Call>, due: int, open: int, reasons: array<string, int>, next: int|null} `reasons`: how many calls of the scope each reason has, whatever $reasons is
     */
    public function list(string $scope, string $userId, int $perPage, int $offset, array $reasons = []): array
    {
        $scoped = Call::query()->where('status', '!=', 'done');
        match ($scope) {
            'mine' => $scoped->where('status', 'claimed')->where('claimed_by', $userId),
            'due' => $scoped->where('due_at', '<=', now()),
            'all' => null,
        };
        $byReason = [];
        foreach ((clone $scoped)->toBase()->selectRaw('reason, count(*) as n')->groupBy('reason')->orderByRaw('count(*) desc, reason')->get() as $r) {
            $byReason[(string) $r->reason] = (int) $r->n;
        }
        $rows = $scoped->select('*')->selectRaw(self::PRIORITY_SQL.' as priority')->when($reasons !== [], fn ($q) => $q->whereIn('reason', $reasons))->orderByDesc('priority')->orderBy('queued_at')->orderBy('id')->offset($offset)->limit($perPage + 1)->get();
        // the same clock as the list's `due` scope (the app's now(), not the database's: they differ under a test's travel)
        $counts = DB::selectOne("select count(*) filter (where due_at <= ?::timestamptz) as due, count(*) as open from confirmation_calls where status <> 'done'", [now()->toIso8601String()]);

        return [
            'calls' => array_values($rows->take($perPage)->all()),
            'due' => (int) ($counts->due ?? 0),
            'open' => (int) ($counts->open ?? 0),
            'reasons' => $byReason,
            'next' => $rows->count() > $perPage ? $offset + $perPage : null,
        ];
    }

    /** Claims the highest-priority due call (and lets go of any other this agent holds), or null when nothing is due. */
    public function next(string $userId): ?Call
    {
        return DB::transaction(function () use ($userId): ?Call {
            $this->releaseMine($userId, null);
            $row = DB::selectOne(
                'select id from confirmation_calls where due_at <= statement_timestamp()'
                ." and (status = 'queued' or (status = 'claimed' and claimed_until < statement_timestamp()))"
                .' order by '.self::PRIORITY_SQL.' desc, queued_at, id limit 1 for update skip locked',
            );
            if ($row === null) {
                return null;
            }
            $call = Call::query()->findOrFail((string) $row->id);

            return $this->take($call, $userId);
        });
    }

    /** Claims a chosen call. 409 `call-claimed` while someone else holds it, `call-closed` when it is done. */
    public function claim(string $callId, string $userId): Call
    {
        return DB::transaction(function () use ($callId, $userId): Call {
            $call = $this->locked($callId);
            if ($call->status === 'done') {
                throw Problem::conflict('call-closed', 'This call is already done.');
            }
            if ($call->claimedByOther($userId)) {
                throw Problem::conflict('call-claimed', 'Someone else is calling this customer.');
            }
            $this->releaseMine($userId, $call->id);

            return $this->take($call, $userId);
        });
    }

    /** Gives the call back to the queue. 409 `call-not-claimed`. */
    public function release(string $callId, string $userId): Call
    {
        return DB::transaction(function () use ($callId, $userId): Call {
            $call = $this->held($callId, $userId);
            $call->fill(['status' => 'queued', 'claimed_by' => null, 'claimed_until' => null])->save();
            $this->changed($call);

            return $call;
        });
    }

    /** The number to dial, for the agent holding the call: a `tel:` link. Logged; audited for people who see it masked. */
    public function dial(string $callId, string $userId): string
    {
        [$call, $order] = DB::transaction(function () use ($callId, $userId): array {
            $call = $this->held($callId, $userId);
            $order = $this->orders->find($call->order_id) ?? throw Problem::notFound();
            $call->fill(['claimed_until' => now()->addMinutes(self::CLAIM_MINUTES)])->save(); // dialling keeps the claim alive
            $this->attempts->log($order->id, 'call', 'call', ['call_id' => $call->id, 'outcome' => 'dialled', 'agent_id' => $userId]);

            return [$call, $order];
        });
        if (! PersonalDataMask::reveals()) {
            $this->audit->workspace($call->workspace_id, 'orders.call_dialled', $userId, null, ['order_id' => $order->id, 'call_id' => $call->id]);
        }

        return 'tel:+'.$order->customerPhone;
    }

    /**
     * Records how the call went (only by the agent holding it). The order's own conflicts (`address-needs-fix`,
     * `order-on-hold`, `deposit-required`) come back as they are and nothing is recorded.
     */
    public function record(string $callId, string $userId, CallOutcome $outcome, ?string $note, ?Carbon $callbackAt, ?CancelReason $reason): Call
    {
        return DB::transaction(function () use ($callId, $userId, $outcome, $note, $callbackAt, $reason): Call {
            if ($outcome === CallOutcome::Confirmed && ($orderId = Call::query()->whereKey($callId)->value('order_id')) !== null) {
                app(ConfirmOrder::class)->lock((string) $orderId); // before the call's row, the order the engine takes them in
            }
            $call = $this->held($callId, $userId);
            $order = $this->orders->find($call->order_id) ?? throw Problem::notFound();
            $settings = ConfirmationSettings::current()->section('calls');
            $attempts = $call->attempts + 1;

            if ($outcome === CallOutcome::CallBack && ($callbackAt === null || $callbackAt->isPast() || $callbackAt->gt(now()->addDays(self::MAX_CALLBACK_DAYS)))) {
                throw Problem::invalid(['callback_at' => ['Choose when to call back, within the next 14 days.']]);
            }

            // the order first: a refusal by Orders (address, hold, deposit) leaves the call as it was
            match ($outcome) {
                CallOutcome::Confirmed => app(ConfirmOrder::class)->byCall($order, $userId),
                CallOutcome::Cancelled => $this->manage->moveById($order->id, OrderStatus::Cancelled, $userId, 'call', $note, $reason ?? CancelReason::ChangedMind),
                CallOutcome::Refused => $this->manage->moveById($order->id, OrderStatus::Cancelled, $userId, 'call', $note, CancelReason::Fake),
                default => null,
            };

            $this->attempts->log($order->id, 'call', 'call', [
                'call_id' => $call->id, 'outcome' => $outcome->value, 'agent_id' => $userId, 'note' => $note,
                'callback_at' => $outcome === CallOutcome::CallBack ? $callbackAt : null,
            ]);

            $unreachable = $outcome === CallOutcome::NoAnswer && $attempts >= (int) $settings['max_attempts'];
            $call->fill([
                'attempts' => $attempts,
                'last_outcome' => $unreachable ? 'unreachable' : $outcome->value,
                'claimed_by' => null, 'claimed_until' => null,
                ...match (true) {
                    $unreachable, ! $outcome->keepsCall() => ['status' => 'done', 'closed_at' => now()],
                    $outcome === CallOutcome::CallBack => ['status' => 'queued', 'due_at' => $callbackAt, 'callback_at' => $callbackAt],
                    default => ['status' => 'queued', 'due_at' => $this->nextOpening(now()->addMinutes((int) $settings['retry_minutes']))],
                },
            ])->save();
            $this->changed($call);

            return $call;
        });
    }

    /**
     * The API shape, with each call's order (one query for the page). Phones are masked for people without
     * `contacts.pii.view`.
     *
     * @param  list<Call>  $calls
     * @return list<array<string, mixed>>
     */
    public function present(array $calls, string $userId): array
    {
        $orders = $this->orders->many(array_map(fn (Call $c): string => $c->order_id, $calls));
        $reveal = PersonalDataMask::reveals();
        $out = [];
        foreach ($calls as $c) {
            $o = $orders[$c->order_id] ?? null;
            if ($o === null) {
                continue;
            }
            $money = fn (int $amount): array => ['amount' => $amount, 'currency' => $o->currency];
            $priority = $c->priority ?? CallPriority::of($c->order_total, $c->risk_score,
                max(0, now()->getTimestamp() - $c->queued_at->getTimestamp()), $c->last_outcome === 'call_back' && ! $c->due_at->isFuture());
            $out[] = [
                'id' => $c->id,
                'order' => [
                    'id' => $o->id, 'number' => $o->number, 'status' => $o->status->value, 'customer_name' => $o->customerName,
                    'phone' => (string) PersonalDataMask::phone($o->customerPhone, $reveal), 'total' => $money($o->total), 'cod_amount' => $money($o->codAmount),
                    'risk_score' => $o->riskScore, 'governorate' => $o->governorate,
                    'placed_at' => ($o->placedAt === null ? now() : Carbon::instance($o->placedAt))->toIso8601String(), 'contact_id' => $o->contactId,
                ],
                'status' => $c->status,
                'reason' => $c->reason,
                'priority' => (int) $priority,
                'attempts' => $c->attempts,
                'last_outcome' => $c->last_outcome,
                'due_at' => $c->due_at->toIso8601String(),
                'queued_at' => $c->queued_at->toIso8601String(),
                'claimed_by' => $c->status === 'claimed' ? $c->claimed_by : null,
                'claimed_until' => $c->status === 'claimed' ? $c->claimed_until?->toIso8601String() : null,
                'mine' => $c->status === 'claimed' && $c->claimed_by === $userId,
                'closed_at' => $c->closed_at?->toIso8601String(),
            ];
        }

        return $out;
    }

    private function take(Call $call, string $userId): Call
    {
        $call->fill(['status' => 'claimed', 'claimed_by' => $userId, 'claimed_until' => now()->addMinutes(self::CLAIM_MINUTES)])->save();
        $this->changed($call);

        return $call;
    }

    /** An agent holds one call at a time: taking another gives the rest back. */
    private function releaseMine(string $userId, ?string $except): void
    {
        $mine = Call::query()->where('status', 'claimed')->where('claimed_by', $userId)
            ->when($except !== null, fn ($q) => $q->where('id', '!=', $except))->lockForUpdate()->get();
        foreach ($mine as $call) {
            $call->fill(['status' => 'queued', 'claimed_by' => null, 'claimed_until' => null])->save();
            $this->changed($call);
        }
    }

    private function locked(string $callId): Call
    {
        return Call::query()->lockForUpdate()->find($callId) ?? throw Problem::notFound();
    }

    /** The call, locked, when this person holds it (an expired claim still counts until someone else takes it). */
    private function held(string $callId, string $userId): Call
    {
        $call = $this->locked($callId);
        if (! $call->heldBy($userId)) {
            throw Problem::conflict('call-not-claimed', 'Take this call first: someone else holds it, or nobody does.');
        }

        return $call;
    }

    /** Now, or the next opening time when the workspace has working hours (#544). */
    private function nextOpening(Carbon $at): Carbon
    {
        $open = app(WorkingHours::class)->calendar()->addOpenMinutes($at, 0);

        return $open === null ? $at : Carbon::instance($open)->utc(); // the calendar answers in local time: stored as UTC
    }

    private function changed(Call $call): void
    {
        $message = [['channel' => 'inbox:'.$call->workspace_id, 'data' => [
            'type' => 'call.updated', 'id' => $call->id, 'order_id' => $call->order_id, 'status' => $call->status, 'claimed_by' => $call->claimed_by,
        ]]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }
}
