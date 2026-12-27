<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Database\Kept;
use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Application\CustomerAddressReader;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\NormalisedAddress;
use Modules\Confirmation\Domain\AddressRequestStatus;
use Modules\Confirmation\Infrastructure\Models\AddressRequest;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\WhatsApp\Application\MessageHistory;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Asks a customer for their address over WhatsApp and reads the reply (#108):
 *  - started by the confirmation engine (the customer tapped Confirm on an order whose address needs a fix: the window
 *    is open, a session message goes out) or by an agent from the inbox (a session message inside the 24-hour window,
 *    otherwise the seller's address template);
 *  - the reply (text, or a location pin) is read by the normaliser; a confident, deliverable address goes on the order
 *    (and an order the customer confirmed is confirmed); otherwise one focused follow-up, then a person;
 *  - no reply by `expires_at` (the engine's escalation delay): a person.
 * Sends go through SendMessage, so System Lab workspaces stay behind the lab fence. All methods run inside the workspace.
 */
final class AddressCapture
{
    /** The address, then one follow-up. */
    public const MAX_REPLIES = 2;

    /** Tries at an order's request lock: 0, then 50, 100, 200 and 400 ms later (0.75 s in all), then 409. */
    public const LOCK_ATTEMPTS = 5;

    /** SQLSTATEs of a lost race: serialization failure, deadlock, lock timeout. */
    private const CONTENDED = ['40001', '40P01', '55P03'];

    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly SendMessage $send,
        private readonly NumberDirectory $numbers,
        private readonly ConversationReader $conversations,
        private readonly MessageHistory $messages,
        private readonly CustomerAddressReader $reader,
        private readonly Realtime $realtime,
    ) {}

    /**
     * An agent asks (inbox). Idempotent: an open request is returned as it is, nothing sent again.
     *
     * @param  (callable(): void)|null  $beforeTemplate  runs before a template goes out (the `template-sends` limit)
     * @return array{0: AddressRequest, 1: bool} the request, and whether it was created now
     */
    public function requestByAgent(string $orderId, ?string $actorId, ?callable $beforeTemplate = null): array
    {
        try {
            return DB::transaction(fn (): array => $this->askByAgent($orderId, $actorId, $beforeTemplate));
        } catch (QueryException|DeadlockException $e) {
            // a race the database broke (rare): the same answer as a busy lock, never a 500; nothing was written
            throw self::contended($e) ? self::busy() : $e;
        }
    }

    /**
     * @param  (callable(): void)|null  $beforeTemplate
     * @return array{0: AddressRequest, 1: bool}
     */
    private function askByAgent(string $orderId, ?string $actorId, ?callable $beforeTemplate): array
    {
        $order = $this->orders->find($orderId) ?? throw Problem::notFound();
        $this->lockOrder($orderId);

        if (($open = $this->open($orderId)) !== null) {
            return [$open, false];
        }
        if (! $order->status->isPendingConfirmation()) {
            throw Problem::conflict('order-not-pending', 'Only an order waiting for confirmation can be asked for its address.');
        }

        $settings = ConfirmationSettings::current();
        $window = $this->conversations->windowForContact($order->contactId);
        $run = ConfirmationRun::query()->where('order_id', $orderId)->first();
        $numberId = $this->activeNumber($window['number_id'], $run?->number_id, $settings->number_id);
        if ($numberId === null) {
            throw Problem::conflict('no-number', 'Connect a WhatsApp number first.');
        }

        // the window is per business number: a session message only from the number the customer wrote to
        if ($window['open'] && $numberId === $window['number_id']) {
            $channel = 'session';
            $message = new TextMessage($this->askText($order, $settings));
        } elseif ($settings->address_template_name !== null) {
            if ($beforeTemplate !== null) {
                $beforeTemplate();
            }
            $channel = 'template';
            $message = new TemplateMessage($settings->address_template_name, $settings->template_language, [['type' => 'body', 'parameters' => [
                ['type' => 'text', 'text' => self::name($order)],
                ['type' => 'text', 'text' => OutgoingMessages::cleanTemplateText($order->number)],
            ]]]);
        } else {
            throw Problem::conflict('window-closed', 'The customer last wrote more than 24 hours ago. Set an address template in the confirmation settings to ask them now.');
        }

        return $this->createOnce($order, $numberId, $channel, $message, 'agent', $actorId, null, $settings);
    }

    /**
     * The customer tapped Confirm on an order whose address needs a fix (inside the engine's transaction). Takes the
     * order's request lock like an agent's ask, so the two never both send; 409 `address-request-busy` (a Problem: the
     * engine hands the run to a person) when the lock stays taken, never a failed transaction.
     */
    public function requestFromConfirmation(ConfirmationRun $run, OrderSnapshot $order, string $trigger = 'confirmation'): AddressRequest
    {
        $this->lockOrder($order->id);
        if (($open = $this->open($order->id)) !== null) {
            return $this->joinRun($open, $run, $trigger);
        }
        $settings = ConfirmationSettings::current();
        $numberId = $this->activeNumber($run->number_id, null, $settings->number_id)
            ?? throw Problem::conflict('no-number', 'Connect a WhatsApp number first.');

        return $this->createOnce($order, $numberId, 'session', new TextMessage($this->askText($order, $settings)), $trigger, null, $run->id, $settings)[0];
    }

    /**
     * An agent had asked for the address already: nothing is sent again, and the reply now goes on with the run (the order
     * is confirmed, or the customer asked again), which would otherwise wait for ever. Never waits for a reply that is
     * being read right now (it holds the request and then wants the run): busy, a person.
     */
    private function joinRun(AddressRequest $open, ConfirmationRun $run, string $trigger): AddressRequest
    {
        $request = AddressRequest::query()->lock('for update skip locked')->find($open->id);
        if ($request === null || $request->status !== AddressRequestStatus::Awaiting) {
            throw self::busy();
        }
        $request->fill(['run_id' => $run->id, 'trigger' => $trigger])->save();

        return $request;
    }

    /**
     * Inbound messages of a batch (inside the drain's transaction, set-based: one query whatever the batch size): the
     * ones from customers we are waiting on get a job each, after commit.
     *
     * @param  list<array{message_id: string, phone: string}>  $inbound
     * @return list<string> the phones whose replies were taken (they are not a ladder answer)
     */
    public static function routeReplies(array $inbound): array
    {
        if ($inbound === []) {
            return [];
        }
        $phones = array_values(array_unique(array_column($inbound, 'phone')));
        // the status is part of the text: a kept plan can only use the index of the waiting ones when it knows it
        $waiting = array_column(Kept::select("select id, contact_phone from confirmation_address_requests where workspace_id = ? and status = 'awaiting' and contact_phone = any(?::text[]) order by created_at",
            [app(TenantContext::class)->require(), Kept::array($phones)]), 'id', 'contact_phone'); // the newest request per phone wins
        foreach ($inbound as $m) {
            $requestId = $waiting[$m['phone']] ?? null;
            if ($requestId !== null) {
                Jobs\HandleAddressReply::dispatch((string) $requestId, $m['message_id'], $m['phone'])->afterCommit();
            }
        }

        return array_map('strval', array_keys($waiting));
    }

    /** The customer answered: read it, then save it, ask once more, or hand it to a person. */
    public function reply(string $requestId, string $messageId): void
    {
        $content = $this->messages->inboundContent($messageId);
        if ($content === null || ($content['text'] === null && $content['location'] === null)) {
            return; // a voice note, a photo…: the team sees it in the inbox
        }

        DB::transaction(function () use ($requestId, $messageId, $content): void {
            /** @var AddressRequest|null $request */
            $request = AddressRequest::query()->lockForUpdate()->find($requestId);
            if ($request === null || $request->status !== AddressRequestStatus::Awaiting || $request->last_inbound_message_id === $messageId) {
                return;
            }
            $order = $this->orders->find($request->order_id);
            if ($order === null || ! $order->status->isPendingConfirmation()) {
                $this->close($request, AddressRequestStatus::Cancelled, 'settled_elsewhere');

                return;
            }
            if ($content['from'] !== $request->contact_phone) {
                Log::warning('address reply from a different number ignored', ['request' => $requestId]);

                return;
            }

            $location = $content['location'] ?? $request->location;
            $said = trim(implode(' ، ', array_filter([$content['text'], $content['location']['name'] ?? null, $content['location']['address'] ?? null])));
            $text = mb_substr(trim(implode(' ، ', array_filter([$request->text, $said]))), 0, 1000);
            $read = $this->read($text, $location, $order);

            $request->fill([
                'replies' => $request->replies + 1,
                'text' => $text === '' ? null : $text,
                'location' => $location,
                'confidence' => $read->confidence->score,
                'last_inbound_message_id' => $messageId,
            ]);
            OrderTimeline::add($order->id, 'address_reply', null, ['reply' => $request->replies, 'confidence' => $read->confidence->score, 'location' => $location !== null]);
            $settings = ConfirmationSettings::current();
            $language = $settings->customerLanguage();

            if ($read->isGood(AddressNormaliser::lowBelow())) {
                $this->close($request, AddressRequestStatus::Completed, 'captured');
                // the run before the order, as everywhere (ConfirmOrder::lock)
                $run = $request->run_id === null ? null : ConfirmationRun::query()->lockForUpdate()->find($request->run_id);
                $this->manage->captureAddress($order->id, $read);
                if ($request->trigger === 'confirmation' && $run !== null && $this->engine()->confirmAfterAddress($run, $order)) {
                    return; // the engine thanked them for confirming
                }
                // the customer chose to change the address (#111): ask them to confirm the order with it
                if ($request->trigger === 'change' && $run !== null && app(ChangeFlow::class)->afterAddress($run, $order, (string) $read->address->line())) {
                    return;
                }
                $this->say($request, $order, trans('confirmation::address.captured', ['line' => (string) $read->address->line()], $language));

                return;
            }

            if ($request->replies < self::MAX_REPLIES) {
                $asked = self::missing($read);
                $request->fill(['asked' => $asked, 'expires_at' => now()->addMinutes($settings->escalate_after_minutes)])->save();
                $this->say($request, $order, trans("confirmation::address.follow_up.{$asked}", [], $language));
                $this->changed($request);

                return;
            }

            $this->escalate($request, $order, 'address_unclear');
            $this->say($request, $order, trans('confirmation::address.escalated', [], $language));
        });
    }

    /** No reply in time: a person takes it (the minute tick). */
    public function expire(string $requestId): void
    {
        DB::transaction(function () use ($requestId): void {
            /** @var AddressRequest|null $request */
            $request = AddressRequest::query()->lockForUpdate()->find($requestId);
            if ($request === null || $request->status !== AddressRequestStatus::Awaiting || $request->expires_at?->isFuture()) {
                return;
            }
            $order = $this->orders->find($request->order_id);
            if ($order === null || ! $order->status->isPendingConfirmation()) {
                $this->close($request, AddressRequestStatus::Cancelled, 'settled_elsewhere');

                return;
            }
            $this->escalate($request, $order, 'address_no_reply');
        });
    }

    /** The order was settled, or a person fixed the address: stop waiting. */
    public function cancelForOrder(string $orderId, string $outcome): ?AddressRequest
    {
        $request = AddressRequest::query()->where('order_id', $orderId)->where('status', AddressRequestStatus::Awaiting)->lockForUpdate()->first();
        if ($request !== null) {
            $this->close($request, AddressRequestStatus::Cancelled, $outcome);
            $this->changed($request);
        }

        return $request;
    }

    public function latest(string $orderId): ?AddressRequest
    {
        return AddressRequest::query()->where('order_id', $orderId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * One address request per order at most (#108; a partial unique index): taken under the order's lock, so this
     * order's other paths wait; anything else that inserts one at the same moment loses only this savepoint, and its
     * request is returned instead (an enclosing transaction, the engine's, carries on).
     *
     * @return array{0: AddressRequest, 1: bool} the request, and whether it was created now
     */
    private function createOnce(OrderSnapshot $order, string $numberId, string $channel, OutgoingMessage $message, string $trigger, ?string $actorId, ?string $runId, ConfirmationSettings $settings): array
    {
        try {
            return [DB::transaction(fn (): AddressRequest => $this->create($order, $numberId, $channel, $message, $trigger, $actorId, $runId, $settings)), true];
        } catch (UniqueConstraintViolationException) {
            return [$this->open($order->id) ?? throw self::busy(), false];
        }
    }

    /**
     * Serialises the address requests of one order (an agent asking while the customer taps Confirm or Change). A
     * bounded wait, never an unbounded one: `pg_try_advisory_xact_lock` with short back-offs (LOCK_ATTEMPTS), then 409
     * `address-request-busy`. The lock is released with the transaction.
     */
    private function lockOrder(string $orderId): void
    {
        for ($attempt = 1; ; $attempt++) {
            $row = DB::selectOne('select pg_try_advisory_xact_lock(hashtextextended(?, 0)) as locked', ['address-request:'.$orderId]);
            if ($row !== null && (bool) $row->locked) {
                return;
            }
            if ($attempt >= self::LOCK_ATTEMPTS) {
                throw self::busy();
            }
            Sleep::for(50 * 2 ** ($attempt - 1))->milliseconds();
        }
    }

    private static function busy(): Problem
    {
        return Problem::conflict('address-request-busy', 'Another address request for this order is being sent right now. Try again in a moment.');
    }

    private static function contended(QueryException|DeadlockException $e): bool
    {
        if ($e instanceof DeadlockException) {
            return true;
        }
        $state = $e->errorInfo[0] ?? $e->getCode();

        return in_array(is_scalar($state) ? (string) $state : '', self::CONTENDED, true);
    }

    private function create(OrderSnapshot $order, string $numberId, string $channel, OutgoingMessage $message, string $trigger, ?string $actorId, ?string $runId, ConfirmationSettings $settings): AddressRequest
    {
        $sent = $this->send->fromNumber($numberId, PhoneNumber::fromString($order->customerPhone), $message, sentBy: $actorId);
        $request = AddressRequest::query()->create([
            'order_id' => $order->id,
            'run_id' => $runId,
            'contact_phone' => $order->customerPhone,
            'number_id' => $numberId,
            'status' => AddressRequestStatus::Awaiting,
            'trigger' => $trigger,
            'channel' => $channel,
            'requested_by' => $actorId,
            'last_message_id' => $sent->id,
            'expires_at' => now()->addMinutes($settings->escalate_after_minutes),
        ]);
        OrderTimeline::add($order->id, 'address_requested', $actorId, ['trigger' => $trigger, 'channel' => $channel, 'message_id' => $sent->id]);
        $this->changed($request);

        return $request;
    }

    /** @param array{latitude: float, longitude: float, name: string|null, address: string|null}|null $location */
    private function read(string $text, ?array $location, OrderSnapshot $order): NormalisedAddress
    {
        // Egypt's governorates, or the customer's Gulf country's regions (#296); the store's region as the fallback
        return $this->reader->read($text, $order->address, $order->customerPhone, $location);
    }

    /** @return 'area'|'district'|'street'|'details' what to ask for next */
    private static function missing(NormalisedAddress $read): string
    {
        return match (true) {
            $read->address->regionCode() === null && $read->district === null && $read->place === null => 'area',
            $read->district === null && $read->place === null && $read->address->area === null => 'district',
            $read->address->street === null => 'street',
            default => 'details',
        };
    }

    private function escalate(AddressRequest $request, OrderSnapshot $order, string $reason): void
    {
        $this->close($request, AddressRequestStatus::Escalated, $reason);
        $run = $request->run_id === null ? null : ConfirmationRun::query()->lockForUpdate()->find($request->run_id);
        if ($run !== null && in_array($request->trigger, ['confirmation', 'change'], true)) {
            $this->engine()->escalateRun($run, $order, $reason); // needs a call, and the board hears of it
        } else {
            $this->engine()->needsPerson($order, $reason);
        }
        $this->changed($request);
    }

    private function close(AddressRequest $request, AddressRequestStatus $status, string $outcome): void
    {
        $request->fill(['status' => $status, 'outcome' => $outcome, 'resolved_at' => now(), 'expires_at' => null])->save();
    }

    /** A short message inside the window (the customer just wrote). */
    private function say(AddressRequest $request, OrderSnapshot $order, string $text): void
    {
        if ($request->number_id === null || ! $this->numbers->isActive($request->number_id)) {
            return;
        }
        $sent = $this->send->fromNumber($request->number_id, PhoneNumber::fromString($order->customerPhone), new TextMessage($text));
        $request->fill(['last_message_id' => $sent->id])->save();
    }

    private function askText(OrderSnapshot $order, ConfirmationSettings $settings): string
    {
        $language = $settings->customerLanguage();
        $name = self::name($order);

        return trans('confirmation::address.ask', [
            'name' => $name === 'عميلنا' && $language === 'en' ? 'there' : $name,
            'number' => $order->number,
            'amount' => WorkspaceLocale::money($order->amountDue(), $order->currency, $language),
        ], $language);
    }

    private static function name(OrderSnapshot $order): string
    {
        $name = OutgoingMessages::cleanTemplateText($order->customerName ?? '');

        return $name !== '' ? $name : 'عميلنا';
    }

    private function activeNumber(?string ...$candidates): ?string
    {
        foreach ($candidates as $id) {
            if ($id !== null && $this->numbers->isActive($id)) {
                return $id;
            }
        }

        return $this->numbers->defaultNumberId();
    }

    private function open(string $orderId): ?AddressRequest
    {
        return AddressRequest::query()->where('order_id', $orderId)->where('status', AddressRequestStatus::Awaiting)->first();
    }

    /** The inbox shows the request's state on the order bar (after commit). */
    private function changed(AddressRequest $request): void
    {
        $message = [['channel' => 'inbox:'.$request->workspace_id, 'data' => [
            'type' => 'address_request.updated', 'order_id' => $request->order_id, 'request_id' => $request->id, 'status' => $request->status->value,
        ]]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }

    /** Resolved when needed: the engine also starts requests, so neither holds the other at construction. */
    private function engine(): ConfirmationEngine
    {
        return app(ConfirmationEngine::class);
    }
}
