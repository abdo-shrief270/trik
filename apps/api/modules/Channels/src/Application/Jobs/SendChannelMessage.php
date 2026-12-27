<?php

declare(strict_types=1);

namespace Modules\Channels\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Modules\Channels\Application\ChannelReplies;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Application\MetaClients;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\ChannelMessage;
use Throwable;

/**
 * Sends one queued Messenger or Instagram message, in its workspace (queued with it). At most once: the attempt is
 * marked before Meta is asked, so a worker that died mid-call leaves `send-outcome-unknown` (failed) instead of a
 * second copy. A retryable refusal (Meta busy, rate limited) is tried again later; any other fails the message with
 * Meta's reason.
 *
 * Replies to one person leave in the order they were written (Turns), as on WhatsApp: the next one waits until this one is sent or
 * has failed; one that can't be sent for HOLD_SECONDS while another waits is failed (`send-overtaken`, FailOvertakenReply). A message is never
 * sent more than LATE_SECONDS after it was written (`send-too-late`), whatever kept it.
 */
final class SendChannelMessage implements InOrder, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use WaitsItsTurn;

    public const int HOLD_SECONDS = 600;

    public const int LATE_SECONDS = 7200;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    /**
     * @param  string|null  $workspaceId  the workspace it was queued in (the queue carries it too; failed() runs after it is cleared)
     * @param  string|null  $identityId  whom it is for (null in a job of the release before: it keeps no order)
     */
    public function __construct(public readonly string $messageId, public readonly ?string $workspaceId = null, public readonly ?string $identityId = null) {}

    public function turn(): ?Turn
    {
        return ($this->identityId ?? null) === null ? null : new Turn("channel-send:{$this->identityId}", $this->messageId, self::HOLD_SECONDS, exact: true);
    }

    public function handle(MetaClients $clients): void
    {
        $message = ChannelMessage::query()->where('status', 'queued')->find($this->messageId);
        if ($message === null) {
            return;
        }
        if (($message->error['code'] ?? null) === 'sending') {
            $message->update(['status' => 'failed', 'error' => ['code' => 'send-outcome-unknown', 'message' => 'The send was interrupted; it may or may not have reached the customer.']]);

            return;
        }
        if ($message->created_at->diffInSeconds(now()) >= self::LATE_SECONDS) {
            $message->update(['status' => 'failed', 'error' => ['code' => 'send-too-late', 'message' => 'It could not be sent in time, and is too late now. Send it again if it still matters.']]);

            return;
        }
        $account = Account::query()->find($message->account_id);
        if ($account === null || $account->status !== 'active') {
            $message->update(['status' => 'failed', 'error' => ['code' => 'channel-disconnected', 'message' => 'The account was disconnected.']]);

            return;
        }

        // in one statement: a copy of this job on another worker may have read the message at the same moment
        $claimed = ChannelMessage::query()->whereKey($message->id)->where('status', 'queued')->whereRaw("coalesce(error->>'code', '') <> 'sending'")
            ->update(['error' => json_encode(['code' => 'sending'], JSON_THROW_ON_ERROR)]);
        if ($claimed === 0) {
            return;
        }
        $message->forceFill(['error' => ['code' => 'sending']])->syncOriginal();
        try {
            ChannelReplies::deliver($message, $account, $clients);
        } catch (MetaRequestFailed $e) {
            if ($e->errorCode === 'meta-no-answer') {
                // the request reached Meta but no answer came back: it may have been delivered, so never sent twice
                $message->update(['status' => 'failed', 'error' => ['code' => 'send-outcome-unknown', 'message' => 'Meta did not answer; the message may or may not have reached the customer.']]);

                return;
            }
            if ($e->retryable && $this->attempts() < $this->tries) {
                $message->update(['error' => null]);
                $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);

                return;
            }
            $message->update(['status' => 'failed', 'error' => ['code' => $e->errorCode, 'message' => Str::limit($e->getMessage(), 300)]]);
        }
    }

    public function failed(Throwable $e): void
    {
        $write = function () use ($e): void {
            ChannelMessage::query()->whereKey($this->messageId)->where('status', 'queued')
                ->update(['status' => 'failed', 'error' => json_encode(['code' => 'send-failed', 'message' => class_basename($e)], JSON_THROW_ON_ERROR)]);
        };
        $this->workspaceId === null ? $write() : app(TenantContext::class)->run($this->workspaceId, $write);
    }
}
