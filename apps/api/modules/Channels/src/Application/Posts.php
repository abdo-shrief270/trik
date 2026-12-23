<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Domain\Meta\InboundPost;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\Comment;

/**
 * The posts comments are on (W16), as far as Meta's webhooks told us: a Page's `feed` names its new posts (caption and
 * picture), and a comment names its post's address. Meta is never asked for more: a post from before the account was
 * connected, and Instagram's (its webhooks only give the media's id), have nothing to show.
 */
final class Posts
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * Keeps what these webhooks say; a later one fills in or replaces what it carries and never clears the rest.
     *
     * @param  list<InboundPost>  $posts
     */
    public function remember(Account $account, array $posts): void
    {
        foreach ($posts as $p) {
            DB::statement(<<<'SQL'
                insert into channels_posts as c (account_id, post_id, workspace_id, caption, picture_url, permalink_url, posted_at, created_at, updated_at)
                values (?::uuid, ?, ?::uuid, ?, ?, ?, ?::timestamptz, now(), now())
                on conflict (account_id, post_id) do update set
                    caption = coalesce(excluded.caption, c.caption), picture_url = coalesce(excluded.picture_url, c.picture_url),
                    permalink_url = coalesce(excluded.permalink_url, c.permalink_url), posted_at = coalesce(c.posted_at, excluded.posted_at), updated_at = now()
                where (excluded.caption, excluded.picture_url, excluded.permalink_url) is distinct from (c.caption, c.picture_url, c.permalink_url)
                SQL, [$account->id, $p->postId, $this->tenant->require(), $p->caption, $p->pictureUrl, $p->permalinkUrl,
                $p->timestamp === null ? null : (new DateTimeImmutable('@'.$p->timestamp))->format(DATE_ATOM)]);
        }
    }

    /**
     * Each comment's post, with how many comments it has and how many are open: two queries for the page.
     *
     * @param  list<Comment>  $comments
     * @return array<string, array<string, mixed>|null> comment id => its post (null: Meta named none)
     */
    public function forComments(array $comments): array
    {
        $keys = [];
        foreach ($comments as $c) {
            if ($c->post_id !== null) {
                $keys[$c->account_id.'|'.$c->post_id] = [$c->account_id, $c->post_id];
            }
        }
        $posts = [];
        $totals = [];
        if ($keys !== []) {
            $marks = implode(', ', array_fill(0, count($keys), '(?::uuid, ?)'));
            $bindings = [$this->tenant->require(), ...array_merge(...array_values($keys))];
            foreach (DB::select("select account_id, post_id, caption, picture_url, permalink_url, posted_at from channels_posts where workspace_id = ?::uuid and (account_id, post_id) in ({$marks})", $bindings) as $r) {
                $posts[$r->account_id.'|'.$r->post_id] = $r;
            }
            foreach (DB::select("select account_id, post_id, count(*) as n, count(*) filter (where status = 'open') as open from channels_comments where workspace_id = ?::uuid and (account_id, post_id) in ({$marks}) group by account_id, post_id", $bindings) as $r) {
                $totals[$r->account_id.'|'.$r->post_id] = $r;
            }
        }

        $out = [];
        foreach ($comments as $c) {
            $post = $posts[$c->account_id.'|'.$c->post_id] ?? null;
            $total = $totals[$c->account_id.'|'.$c->post_id] ?? null;
            $out[$c->id] = $c->post_id === null ? null : [
                'id' => $c->post_id,
                'caption' => $post?->caption,
                'picture_url' => $post?->picture_url,
                'permalink_url' => $post?->permalink_url,
                'posted_at' => $post?->posted_at === null ? null : (new DateTimeImmutable((string) $post->posted_at))->format(DATE_ATOM),
                'comments' => (int) ($total->n ?? 0),
                'open' => (int) ($total->open ?? 0),
            ];
        }

        return $out;
    }
}
