<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Modules\Channels\Domain\CommentText;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\Comment;
use Modules\Channels\Infrastructure\Models\CommentRule;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Workspaces\Application\AuditLog;

/**
 * Comment-to-message (#254) and automatic public replies (#274): the first active rule (by position) whose account,
 * posts and keywords match a new comment answers it, once. Never a comment by the account itself (the parser drops
 * those), never a reply to a reply, at most one automatic private message per commenter and post in
 * `auto_reply_author_hours`, and the account's hourly limits apply: a comment over a limit stays open for a person
 * (`rule_outcome` says why). A commenter the team linked to a customer (the same person writing to that account, linked
 * to a customer; on Facebook through the Page-scoped id Meta named when one of their comments got a private reply) gets
 * no automatic answer at all when that customer is blocked (#72, `blocked`) or opted out of messages (ContactConsents'
 * utility rule, `opted-out`): the comment stays open for a person.
 */
final class CommentRules
{
    public const int MAX_RULES = 50;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Comments $comments,
        private readonly AuditLog $audit,
        private readonly Identities $identities,
        private readonly ContactDirectory $contacts,
        private readonly ContactConsents $consents,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(array $data, ?string $userId): CommentRule
    {
        if (CommentRule::query()->count() >= self::MAX_RULES) {
            throw Problem::conflict('comment-rule-limit', 'A workspace can have up to '.self::MAX_RULES.' comment rules.');
        }
        $this->checkAccount($data['account_id'] ?? null);
        $clean = self::clean($data);
        if (($clean['private_reply'] ?? null) === null && ($clean['public_replies'] ?? []) === []) {
            throw Problem::invalid(['private_reply' => ['A rule sends a private message, a public reply, or both.']]);
        }
        $rule = CommentRule::query()->create([...$clean, 'created_by' => $userId]);
        $this->audit->workspace($this->tenant->require(), 'channels.comment_rule_created', $userId, data: ['rule_id' => $rule->id, 'name' => $rule->name]);

        return $rule;
    }

    /** @param array<string, mixed> $data */
    public function update(string $id, array $data, ?string $userId): CommentRule
    {
        $rule = CommentRule::query()->find($id) ?? throw Problem::notFound();
        if (array_key_exists('account_id', $data)) {
            $this->checkAccount($data['account_id']);
        }
        $rule->fill(self::clean($data));
        if ($rule->private_reply === null && $rule->public_replies === []) {
            throw Problem::invalid(['private_reply' => ['A rule sends a private message, a public reply, or both.']]);
        }
        $rule->save();
        $this->audit->workspace($this->tenant->require(), 'channels.comment_rule_updated', $userId, data: ['rule_id' => $rule->id, 'name' => $rule->name]);

        return $rule;
    }

    public function delete(string $id, ?string $userId): void
    {
        $rule = CommentRule::query()->find($id) ?? throw Problem::notFound();
        $rule->delete();
        $this->audit->workspace($this->tenant->require(), 'channels.comment_rule_deleted', $userId, data: ['rule_id' => $rule->id, 'name' => $rule->name]);
    }

    /** Runs the rules on one new comment (AnswerComment, on the queue). */
    public function answer(string $commentId): void
    {
        $comment = Comment::query()->find($commentId);
        if ($comment === null || $comment->rule_outcome !== null || $comment->status !== 'open') {
            return;
        }
        $rule = $this->match($comment);
        if ($rule === null) {
            $comment->update(['rule_outcome' => 'no-match']);

            return;
        }
        $refused = $this->refusedCommenter($comment);
        if ($refused !== null) {
            $comment->update(['rule_id' => $rule->id, 'rule_outcome' => $refused]);

            return;
        }
        $comment->update(['rule_id' => $rule->id, 'rule_outcome' => 'matched']);
        $outcome = [];

        if ($rule->private_reply !== null) {
            $outcome[] = $this->privately($comment, $rule);
        }
        if ($rule->public_replies !== [] && $comment->public_reply_at === null) {
            $text = $rule->public_replies[crc32($comment->comment_id) % count($rule->public_replies)];
            try {
                $this->comments->reply($comment->id, $text, null);
                $outcome[] = 'public-sent';
            } catch (Problem $p) {
                $outcome[] = 'public-'.$p->problemCode;
            }
        }
        Comment::query()->whereKey($comment->id)->update(['rule_outcome' => mb_substr(implode(',', $outcome), 0, 20), 'updated_at' => now()]);
    }

    private function privately(Comment $comment, CommentRule $rule): string
    {
        $hours = max(0, (int) config('channels.meta.auto_reply_author_hours', 24));
        $recent = $hours > 0 && $comment->author_id !== null && Comment::query()->where('account_id', $comment->account_id)
            ->where('author_id', $comment->author_id)->where('post_id', $comment->post_id)->whereKeyNot($comment->id)
            ->whereNull('private_reply_by')->where('private_reply_at', '>', now()->subHours($hours))->exists();
        if ($recent) {
            return 'private-repeat';
        }
        try {
            $this->comments->privateReply($comment->id, (string) $rule->private_reply, null, $rule->id);

            return 'private-sent';
        } catch (Problem $p) {
            Log::info('channels.private_reply_skipped', ['comment_id' => $comment->id, 'code' => $p->problemCode]);

            return 'private-'.mb_substr($p->problemCode, 0, 10);
        }
    }

    /**
     * `blocked` or `opted-out` when the commenter is linked to a customer who must not get an automatic answer; null
     * otherwise (most commenters are nobody's customer yet: Meta gives no phone).
     */
    private function refusedCommenter(Comment $comment): ?string
    {
        $contactIds = $comment->author_id === null ? [] : $this->identities->linkedContactsOfCommenter($comment->account_id, $comment->author_id);
        $optedOut = false;
        foreach ($contactIds as $contactId) {
            $customer = $this->contacts->details($contactId);
            if ($customer === null) {
                continue;
            }
            if ($customer['blocked']) {
                return 'blocked';
            }
            $optedOut = $optedOut || ! $this->consents->mayReceive($contactId, ConsentPurpose::Utility);
        }

        return $optedOut ? 'opted-out' : null;
    }

    private function match(Comment $comment): ?CommentRule
    {
        if ($comment->parent_id !== null) {
            return null; // replies inside a thread are conversations, not new interest
        }
        $rules = CommentRule::query()->where('active', true)
            ->where(fn ($q) => $q->whereNull('account_id')->orWhere('account_id', $comment->account_id))
            ->orderBy('position')->orderBy('id')->get();
        foreach ($rules as $rule) {
            if ($rule->post_ids !== [] && ! in_array($comment->post_id, $rule->post_ids, true)) {
                continue;
            }
            if (CommentText::matches($rule->keywords, (string) $comment->text)) {
                return $rule;
            }
        }

        return null;
    }

    private function checkAccount(mixed $accountId): void
    {
        if ($accountId !== null && ! Account::query()->whereKey($accountId)->whereIn('kind', ['messenger', 'instagram'])->exists()) {
            throw Problem::invalid(['account_id' => ['Not a Facebook Page or Instagram account of this workspace.']]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function clean(array $data): array
    {
        $out = array_intersect_key($data, array_flip(['account_id', 'name', 'keywords', 'post_ids', 'private_reply', 'public_replies', 'active', 'position']));
        foreach (['keywords', 'post_ids', 'public_replies'] as $list) {
            if (array_key_exists($list, $out)) {
                $out[$list] = array_values(array_unique(array_filter(array_map(fn (mixed $v): string => trim((string) $v), (array) ($out[$list] ?? [])), fn (string $v): bool => $v !== '')));
            }
        }
        if (array_key_exists('private_reply', $out)) {
            $out['private_reply'] = is_string($out['private_reply']) && trim($out['private_reply']) !== '' ? trim($out['private_reply']) : null;
        }

        return $out;
    }
}
