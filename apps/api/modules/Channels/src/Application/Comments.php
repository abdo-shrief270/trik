<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Application\Jobs\AnswerComment;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Domain\Meta\InboundComment;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\Comment;

/**
 * Comments on the workspace's posts and ads (#274) and their answers: one public reply and one private message per
 * comment (Meta allows one private reply per comment, within 7 days of it), hiding, and done/open. Replies and private
 * messages count against the account's hourly limits (config channels.meta.*_per_hour), whoever sends them.
 */
final class Comments
{
    public const int PRIVATE_REPLY_DAYS = 7;

    /** A public reply is sent only while its claim has this much time left (the Graph client's 15 s, and some). */
    private const int SEND_MARGIN_SECONDS = 20;

    public function __construct(private readonly TenantContext $tenant, private readonly MetaClients $clients, private readonly Identities $identities, private readonly Posts $posts) {}

    /** Are comments on for the workspace (Instagram or Messenger)? */
    public function visible(): bool
    {
        $ws = $this->tenant->require();

        return Features::enabled('instagram', $ws) || Features::enabled('messenger', $ws);
    }

    /** The comments waiting for someone (W16). */
    public function openCount(): int
    {
        return Comment::query()->where('status', 'open')->count();
    }

    /**
     * Comments with the post they are on (W16).
     *
     * @param  list<Comment>  $comments
     * @return array<string, array<string, mixed>> comment id => its API shape
     */
    public function present(array $comments): array
    {
        $posts = $this->posts->forComments($comments);
        $out = [];
        foreach ($comments as $c) {
            $out[$c->id] = [...$c->toApi(), 'post' => $posts[$c->id] ?? null];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function one(Comment $comment): array
    {
        return $this->present([$comment])[$comment->id];
    }

    /**
     * New comments (each once), then their rules on the queue.
     *
     * @param  list<InboundComment>  $comments
     */
    public function ingest(Account $account, array $comments): void
    {
        $values = [];
        $bindings = [];
        foreach ($comments as $c) {
            $values[] = '(?::uuid, ?, ?, ?, ?, ?, ?, ?::timestamptz)';
            array_push($bindings, (string) Str::uuid7(), $c->commentId, $c->postId, $c->parentId, $c->authorId, $c->authorName, $c->text,
                (new DateTimeImmutable('@'.$c->timestamp))->format(DATE_ATOM));
        }
        $rows = DB::select(sprintf(<<<'SQL'
            insert into channels_comments (id, workspace_id, account_id, channel, comment_id, post_id, parent_id, author_id, author_name, text, commented_at, created_at, updated_at)
            select v.id, ?::uuid, ?::uuid, ?, v.comment_id, v.post_id, v.parent_id, v.author_id, v.author_name, v.text, v.at, now(), now()
            from (values %s) as v (id, comment_id, post_id, parent_id, author_id, author_name, text, at)
            on conflict (account_id, comment_id) do nothing
            returning id
            SQL, implode(', ', $values)), [$this->tenant->require(), $account->id, $account->kind === Channel::Instagram ? 'instagram' : 'facebook', ...$bindings]);

        $hasRules = $rows !== [] && DB::table('channels_comment_rules')->where('active', true)
            ->where(fn ($q) => $q->whereNull('account_id')->orWhere('account_id', $account->id))->exists();
        if ($hasRules) {
            foreach ($rows as $row) {
                AnswerComment::dispatch((string) $row->id)->afterCommit();
            }
        }
    }

    /**
     * One public reply under the comment. The row is claimed first (public_reply_at, set only while it is null), so two
     * people (or a rule and a person) answering at the same moment never both post (409 `comment-replied`); a refusal by
     * Meta, or the hourly limit, gives the claim back.
     *
     * A claim with no reply id older than `channels.meta.public_reply_claim_seconds` (120) can be claimed again: a worker
     * that died, or an error that escaped between the claim and Meta's answer, would otherwise leave the comment
     * unanswerable for good. The claim is one conditional UPDATE (Postgres re-checks the condition on the locked row),
     * so two people taking over a stale claim at once still get one 200 and one 409. The timeout is well above the
     * Graph client's (15 s in all), and a claim that got old before Meta was asked (a stalled worker: Redis, the
     * database) is given back instead of posting: whoever may take it over next never posts next to a request still on
     * its way. A late failure gives back only its own claim, never a newer one.
     *
     * Only an answer that proves nothing was posted (a refusal, a connection never made, the limit) gives the claim back
     * at once. When Meta got the request and the outcome is unknown (a read timeout, a 5xx, a success without an id)
     * the claim stays until it gets stale (503 `meta-no-answer`), so a retry never posts twice.
     */
    public function reply(string $commentId, string $text, ?string $userId): Comment
    {
        [$comment, $account, $token] = $this->forAnswer($commentId);
        $claimedAt = now();
        $stale = $claimedAt->copy()->subSeconds(self::claimSeconds());
        $claimed = Comment::query()->whereKey($comment->id)->whereNull('public_reply_id')
            ->where(fn ($q) => $q->whereNull('public_reply_at')->orWhere('public_reply_at', '<', $stale))
            ->update(['public_reply_at' => $claimedAt, 'public_reply_by' => $userId, 'public_reply_text' => $text, 'updated_at' => now()]);
        if ($claimed === 0) {
            throw Problem::conflict('comment-replied', 'This comment has a reply already.');
        }
        $giveBack = fn (): int => Comment::query()->whereKey($comment->id)->whereNull('public_reply_id')->where('public_reply_at', $claimedAt)
            ->update(['public_reply_at' => null, 'public_reply_by' => null, 'public_reply_text' => null, 'updated_at' => now()]);
        try {
            $this->limit('public', $account, 'public_replies_per_hour');
            if ($claimedAt->diffInSeconds(now(), true) > self::claimSeconds() - self::SEND_MARGIN_SECONDS) {
                throw new MetaRequestFailed('The claim got old before Meta was asked.', 'meta-unavailable', true);
            }
            $id = $this->clients->for($account->workspace_id)->publicReply($this->kind($account), $token, $comment->comment_id, $text);
        } catch (MetaRequestFailed $e) {
            if ($e->mayHaveBeenCarriedOut()) {
                // Meta got it and may have posted (a read timeout, a 5xx): the claim holds until it gets stale, so a
                // retry in the meantime is refused instead of posting a second reply
                throw new Problem(503, 'meta-no-answer', 'Service Unavailable', 'Meta did not confirm the reply: it may be on the post already. Check the post; you can try again in a few minutes.', [], ['Retry-After' => (string) self::claimSeconds()]);
            }
            $giveBack();
            throw self::problem($e);
        } catch (Problem $e) {
            $giveBack();
            throw $e;
        }
        Comment::query()->whereKey($comment->id)->update(['public_reply_id' => $id, 'status' => 'done', 'updated_at' => now()]);

        return $comment->refresh();
    }

    /**
     * One private message to the comment's author (#254). The row is claimed first (private_reply_at, under a lock), so
     * two people (or a rule and a person) can never both send one; a refusal by Meta gives the claim back.
     */
    public function privateReply(string $commentId, string $text, ?string $userId, ?string $ruleId = null): Comment
    {
        [$comment, $account, $token] = $this->forAnswer($commentId);
        if ($comment->commented_at->lt(now()->subDays(self::PRIVATE_REPLY_DAYS))) {
            throw Problem::conflict('private-reply-window-closed', 'Meta allows a private reply only within 7 days of the comment.');
        }
        $claimed = DB::transaction(fn (): int => Comment::query()->whereKey($comment->id)->whereNull('private_reply_at')
            ->update(['private_reply_at' => now(), 'private_reply_by' => $userId, 'private_reply_text' => $text, 'rule_id' => $ruleId ?? $comment->rule_id, 'updated_at' => now()]));
        if ($claimed === 0) {
            throw Problem::conflict('private-reply-sent', 'This comment\'s author already got a private message (Meta allows one per comment).');
        }
        try {
            $this->limit('private', $account, 'private_replies_per_hour');
            $sent = $this->clients->for($account->workspace_id)->privateReply($this->kind($account), (string) ($account->page_id ?? $account->external_id), $token, $comment->comment_id, $text);
        } catch (MetaRequestFailed|Problem $e) {
            Comment::query()->whereKey($comment->id)->update(['private_reply_at' => null, 'private_reply_by' => null, 'private_reply_text' => null, 'updated_at' => now()]);
            throw $e instanceof Problem ? $e : self::problem($e);
        }
        Comment::query()->whereKey($comment->id)->update(['private_reply_message_id' => $sent->messageId, 'status' => 'done', 'updated_at' => now()]);
        if ($sent->recipientId !== null && $comment->author_id !== null && $account->kind === Channel::Messenger) {
            // the commenter's Page-scoped id: their later comments find their Messenger person (block and opt-out checks)
            $this->identities->rememberCommenter($account, $comment->author_id, $sent->recipientId, $comment->comment_id);
        }

        return $comment->refresh();
    }

    /** How long a public reply's claim without a reply id holds (at least 30 s: above the Graph client's timeout). */
    public static function claimSeconds(): int
    {
        return max(30, (int) config('channels.meta.public_reply_claim_seconds', 120));
    }

    public function hide(string $commentId, bool $hidden): Comment
    {
        [$comment, $account, $token] = $this->forAnswer($commentId);
        try {
            $this->clients->for($account->workspace_id)->hideComment($this->kind($account), $token, $comment->comment_id, $hidden);
        } catch (MetaRequestFailed $e) {
            throw self::problem($e);
        }
        $comment->update(['is_hidden' => $hidden]);

        return $comment;
    }

    /** @return array{0: Comment, 1: Account, 2: string} */
    private function forAnswer(string $commentId): array
    {
        $comment = Comment::query()->find($commentId) ?? throw Problem::notFound();
        $account = ChannelAccounts::sendable($comment->account_id);
        $token = ChannelAccounts::token($account) ?? throw Problem::conflict('secret-unreadable', 'This account\'s token can no longer be read. Connect it again.');

        return [$comment, $account, $token];
    }

    /** The account's hourly limit (Meta's rate limits, kept well under). */
    public function limit(string $what, Account $account, string $setting): void
    {
        $key = "channels:{$what}-replies:{$account->id}";
        $max = max(1, (int) config("channels.meta.{$setting}", 60));
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new Problem(429, 'reply-rate-limited', 'Too Many Requests', 'This account sent as many replies as Meta allows for now. Try again later.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 3600);
    }

    private function kind(Account $account): string
    {
        return $account->kind->value;
    }

    public static function problem(MetaRequestFailed $e): Problem
    {
        return match ($e->errorCode) {
            'token-invalid' => Problem::conflict('channel-token-invalid', 'Meta no longer accepts this account\'s token. Connect it again.'),
            'recipient-unavailable' => Problem::conflict('recipient-unavailable', 'Meta says this person can\'t receive messages from this account.'),
            'window-closed' => Problem::conflict('window-closed', 'Meta refused it: outside the time allowed to answer.'),
            'meta-not-configured' => Problem::make(503, 'meta-not-configured', 'Instagram and Messenger are not set up on this server yet.'),
            default => $e->retryable
                ? new Problem(503, 'meta-unavailable', 'Service Unavailable', 'Meta did not answer. Try again in a moment.', [], ['Retry-After' => '30'])
                : Problem::unprocessable('meta-refused', 'Meta refused it: '.Str::limit($e->getMessage(), 200)),
        };
    }
}
