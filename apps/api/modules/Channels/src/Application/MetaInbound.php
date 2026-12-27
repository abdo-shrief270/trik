<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Features\Features;
use App\Support\Queue\StoredJobs;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Domain\Meta\InboundMessage;
use Modules\Channels\Domain\Meta\MetaWebhook;
use Modules\Channels\Domain\Meta\Receipt;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\MetaEvent;
use Modules\Inbox\Application\ChannelActivity;
use Modules\Inbox\Application\RecordChannelActivity;

/**
 * Processes one stored Meta delivery (#81, #82, #274) inside its workspace: the people (identities, with their names
 * read once from Meta), the messages (once each: Meta redelivers, and echoes of what Trik sent find their row), read and
 * delivery receipts, and comments (queued for their rules). All of a delivery is written in one transaction, with the jobs it sets off (StoredJobs)
 * and the note that it is done, so a killed worker leaves all of it or nothing; Meta is only asked for names, before it.
 */
final class MetaInbound
{
    public function __construct(
        private readonly Identities $identities,
        private readonly RecordChannelActivity $inbox,
        private readonly MetaClients $clients,
        private readonly Comments $comments,
        private readonly Posts $posts,
        private readonly StoredJobs $jobs,
    ) {}

    /** Marks the delivery `done` or `ignored`. Safe to run again: one that is no longer pending is left alone. */
    public function process(MetaEvent $event): void
    {
        $account = Account::query()->find($event->account_id);
        if ($account === null || $account->status !== 'active' || ! Features::enabled($account->kind->value, $account->workspace_id)) {
            $this->done($event, 'ignored');

            return;
        }
        $entry = $event->payload['entry'] ?? null;
        if (! is_array($entry)) {
            $this->done($event, 'ignored');

            return;
        }
        $parsed = MetaWebhook::parse($account->kind->value, $entry, $account->ownIds());

        $people = $parsed['messages'] === [] ? [] : $this->people($account, $parsed['messages'], $event->attempts > 1);
        DB::transaction(function () use ($event, $account, $parsed, $people): void {
            if (MetaEvent::query()->whereKey($event->id)->where('status', 'pending')->lockForUpdate()->doesntExist()) {
                return;
            }
            $this->jobs->with(function () use ($event, $account, $parsed, $people): void {
                if ($parsed['messages'] !== []) {
                    $this->messages($account, $parsed['messages'], $people);
                }
                if ($parsed['receipts'] !== []) {
                    $this->receipts($account, $parsed['receipts']);
                }
                if ($parsed['posts'] !== []) {
                    $this->posts->remember($account, $parsed['posts']); // before the comments: they are read with their post
                }
                if ($parsed['comments'] !== []) {
                    $this->comments->ingest($account, $parsed['comments']);
                }
                $this->done($event, 'done');
            });
        }, attempts: 3);
    }

    private function done(MetaEvent $event, string $status): void
    {
        // a statement, not the model: the transaction may run again after a deadlock
        MetaEvent::query()->whereKey($event->id)->update(['status' => $status, 'processed_at' => now(), 'error' => null]);
    }

    /**
     * Who wrote (or was written to), with the names of the new ones; when it is tried again, of those the first try left without one.
     *
     * @param  list<InboundMessage>  $messages
     * @return array<string, array{id: string, created: bool}>
     */
    private function people(Account $account, array $messages, bool $again): array
    {
        $people = $this->identities->ensure($account, array_map(fn (InboundMessage $m): string => $m->customerId, $messages));
        if ($again && $people !== []) {
            $nameless = DB::table('channels_identities')->whereIn('id', array_column($people, 'id'))->whereNull('name')->whereNull('username')->pluck('id')->all();
            $people = array_map(fn (array $p): array => ['id' => $p['id'], 'created' => $p['created'] || in_array($p['id'], $nameless, true)], $people);
        }
        $this->names($account, $people);

        return $people;
    }

    /**
     * @param  list<InboundMessage>  $messages
     * @param  array<string, array{id: string, created: bool}>  $people
     */
    private function messages(Account $account, array $messages, array $people): void
    {
        DB::transaction(function () use ($account, $messages, $people): void {
            $values = [];
            $bindings = [];
            usort($messages, fn (InboundMessage $a, InboundMessage $b): int => $a->timestamp <=> $b->timestamp);
            foreach ($messages as $m) {
                $values[] = '(?::uuid, ?::uuid, ?, ?, ?::jsonb, ?, ?, ?::timestamptz)';
                array_push($bindings, (string) Str::uuid7(), $people[$m->customerId]['id'], $m->echo ? 'out' : 'in', $m->type,
                    json_encode($m->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $m->mid, $m->echo ? 'sent' : 'received',
                    (new DateTimeImmutable('@'.$m->timestamp))->format(DATE_ATOM));
            }
            $rows = DB::select(sprintf(<<<'SQL'
                insert into channels_messages (id, workspace_id, account_id, identity_id, channel, direction, type, body, provider_message_id, status, sent_at, created_at, updated_at)
                select v.id, ?::uuid, ?::uuid, v.identity_id, ?, v.direction, v.type, v.body, v.mid, v.status,
                       case when v.direction = 'out' then v.at end, v.at, now()
                from (values %s) as v (id, identity_id, direction, type, body, mid, status, at)
                on conflict (account_id, provider_message_id) where provider_message_id is not null do nothing
                returning identity_id, direction, type, body, created_at
                SQL, implode(', ', $values)), [$account->workspace_id, $account->id, $account->kind->value, ...$bindings]);

            $activity = [];
            $inbound = [];
            foreach ($rows as $r) {
                $body = json_decode((string) $r->body, true);
                $at = new DateTimeImmutable((string) $r->created_at);
                $activity[] = new ChannelActivity((string) $r->identity_id, $account->kind->value, (string) $r->direction, $at, (string) $r->type,
                    is_array($body) && is_string($body['text'] ?? null) ? $body['text'] : null);
                if ($r->direction === 'in' && (! isset($inbound[(string) $r->identity_id]) || $inbound[(string) $r->identity_id] < $at)) {
                    $inbound[(string) $r->identity_id] = $at;
                }
            }
            foreach ($inbound as $identityId => $at) {
                DB::table('channels_identities')->where('id', $identityId)
                    ->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhere('last_inbound_at', '<', $at->format(DATE_ATOM)))
                    ->update(['last_inbound_at' => $at->format(DATE_ATOM), 'updated_at' => now()]);
            }
            if ($activity !== []) {
                $this->inbox->record($account->workspace_id, $activity);
            }
        });
    }

    /** @param list<Receipt> $receipts */
    private function receipts(Account $account, array $receipts): void
    {
        $people = DB::table('channels_identities')->where('account_id', $account->id)
            ->whereIn('external_id', array_values(array_unique(array_map(fn (Receipt $r): string => $r->customerId, $receipts))))->pluck('id', 'external_id');
        foreach ($receipts as $r) {
            $identity = $people[$r->customerId] ?? null;
            if (! is_string($identity)) {
                continue;
            }
            $q = DB::table('channels_messages')->where('identity_id', $identity)->where('direction', 'out');
            if ($r->mid !== null) {
                $at = DB::table('channels_messages')->where('identity_id', $identity)->where('provider_message_id', $r->mid)->value('created_at');
                if ($at === null) {
                    continue;
                }
                $q->where('created_at', '<=', $at);
            } elseif ($r->watermark !== null) {
                $q->where('created_at', '<=', (new DateTimeImmutable('@'.intdiv($r->watermark, $r->watermark > 100_000_000_000 ? 1000 : 1)))->format(DATE_ATOM));
            } else {
                continue;
            }
            if ($r->kind === 'read') {
                $q->whereIn('status', ['sent', 'delivered'])->update(['status' => 'read', 'read_at' => now(), 'updated_at' => now()]);
            } else {
                $q->where('status', 'sent')->update(['status' => 'delivered', 'updated_at' => now()]);
            }
        }
    }

    /**
     * New people's names, read once from Meta (best effort: a person without a name still gets their messages).
     *
     * @param  array<string, array{id: string, created: bool}>  $people
     */
    private function names(Account $account, array $people): void
    {
        $token = ChannelAccounts::token($account);
        if ($token === null) {
            return;
        }
        $client = $this->clients->for($account->workspace_id);
        foreach ($people as $external => $p) {
            if (! $p['created']) {
                continue;
            }
            try {
                $profile = $client->profile($account->kind->value, $token, (string) $external);
                DB::table('channels_identities')->where('id', $p['id'])->update(['name' => $profile['name'], 'username' => $profile['username'], 'updated_at' => now()]);
            } catch (MetaRequestFailed $e) {
                Log::info('channels.profile_unavailable', ['account_id' => $account->id, 'code' => $e->errorCode]);
            }
        }
    }
}
