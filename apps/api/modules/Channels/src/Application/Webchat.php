<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Identity\UserLookup;
use App\Support\Queue\StoredJobs;
use App\Support\Realtime\ConnectionToken;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Channels\Domain\AllowedOrigin;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Domain\FirstName;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Domain\RefToken;
use Modules\Channels\Domain\VisitorToken;
use Modules\Channels\Domain\WhatsAppLink;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\ChannelMessage;
use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\Channels\Infrastructure\Models\Handoff;
use Modules\Channels\Infrastructure\Models\Identity;
use Modules\Inbox\Application\ChannelActivity;
use Modules\Inbox\Application\ConversationReader;
use Modules\Inbox\Application\RecordChannelActivity;
use Modules\WhatsApp\Application\NumberDirectory;

/**
 * The website chat's public side (#275), before any workspace is known: the widget key is routed to its workspace
 * (channels_account_route, ids only, on each shard), then everything runs in that workspace. An unknown key, a widget
 * that is off, a workspace without the `webchat` feature or a suspended one all answer the same 404; a site that is
 * not in the widget's allowed origins gets 403 (the browser's Origin header, matched exactly).
 *
 * Visitors are anonymous: a signed token (VisitorToken) names the widget and a random visitor id. Nothing is written
 * until their first message (their identity, conversation and message, in one transaction), so a page view costs no
 * write. Limits per visitor, per IP, per widget, and new visitors per IP; a filled honeypot field is accepted and
 * dropped (bots learn nothing).
 */
final class Webchat
{
    public const int MAX_LINKS = 3;

    public function __construct(
        private readonly MetaRouting $routing,
        private readonly TenantContext $tenant,
        private readonly RecordChannelActivity $inbox,
        private readonly NumberDirectory $numbers,
        private readonly ConversationReader $conversations,
        private readonly UserLookup $users,
        private readonly StoredJobs $jobs,
    ) {}

    public static function channel(string $visitorId): string
    {
        return 'webchat:'.$visitorId;
    }

    /**
     * What the visitor sees of a message: no team member ids, no provider ids; of who answered, the first name only
     * (`agent`, null for the visitor's own and automatic messages).
     *
     * @param  string|null  $sender  the full name of the teammate who sent it
     * @return array{id: string, from: string, text: string|null, agent: string|null, created_at: string}
     */
    public static function visitorMessage(ChannelMessage $m, ?string $sender = null): array
    {
        $text = $m->body['text'] ?? null;

        return ['id' => $m->id, 'from' => $m->direction === 'in' ? 'visitor' : 'business', 'text' => is_string($text) ? $text : null,
            'agent' => $m->direction === 'in' || $m->automatic || $sender === null ? null : FirstName::of($sender), 'created_at' => $m->created_at->toIso8601String()];
    }

    /**
     * Runs $fn in the widget's workspace, or answers 404 / 403.
     *
     * @template T
     *
     * @param  callable(Account): T  $fn
     * @return T
     */
    public function inWidget(string $key, ?string $origin, callable $fn): mixed
    {
        $route = LinkCode::valid($key, WebchatWidgets::KEY_LENGTH) ? $this->routing->route(Channel::Webchat->value, $key) : null;
        if ($route === null || WorkspaceStatus::suspended($route['workspace_id']) || ! Features::enabled('webchat', $route['workspace_id'])) {
            throw Problem::notFound('webchat-not-found', 'Unknown chat.');
        }

        return $this->tenant->run($route['workspace_id'], function () use ($route, $origin, $fn): mixed {
            $widget = Account::query()->whereKey($route['account_id'])->where('status', 'active')->first();
            if ($widget === null || ! (bool) ($widget->settings['enabled'] ?? true)) {
                throw Problem::notFound('webchat-not-found', 'Unknown chat.');
            }
            if (! AllowedOrigin::allows($widget->allowedOrigins(), $origin)) {
                throw Problem::forbidden('origin-not-allowed', 'This website may not use this chat.');
            }

            return $fn($widget);
        });
    }

    /**
     * Opens (or resumes) a visitor's chat: a fresh token (30 days), the widget's greeting, whether WhatsApp is offered,
     * and a real-time connection for their own channel only (null when real time isn't configured: poll instead).
     *
     * @return array<string, mixed>
     */
    public function session(Account $widget, ?string $token, string $ip): array
    {
        self::limit("webchat-sessions:{$ip}", (int) config('channels.webchat.sessions_per_minute', 300), 60);
        $visitor = $token === null ? null : VisitorToken::read(self::secret(), $token, now()->getTimestamp());
        $visitorId = $visitor !== null && $visitor['widget_id'] === $widget->id ? $visitor['visitor_id'] : (string) Str::uuid();
        $expires = now()->addDays(max(1, (int) config('channels.webchat.visitor_days', 30)))->getTimestamp();
        $realtime = null;
        try {
            $realtime = [...ConnectionToken::issue('webchat:'.$visitorId, [self::channel($visitorId)]), 'channel' => self::channel($visitorId)];
        } catch (Problem) {
            // real time not configured: the widget polls GET /messages
        }

        $logo = $widget->settings['logo_url'] ?? null;

        return [
            // whose chat it is (A15)
            'shop' => ['name' => $this->shopName($widget), 'logo_url' => is_string($logo) ? $logo : null],
            'visitor_token' => VisitorToken::issue(self::secret(), $widget->id, $visitorId, $expires),
            'expires_at' => (new DateTimeImmutable('@'.$expires))->format(DATE_ATOM),
            'greeting' => ['ar' => $widget->settings['greeting']['ar'] ?? null, 'en' => $widget->settings['greeting']['en'] ?? null],
            'whatsapp' => is_string($widget->settings['chat_link_id'] ?? null),
            'realtime' => $realtime,
        ];
    }

    /**
     * The visitor's messages, oldest first, and `seen_up_to`: the newest of their own messages the team has seen (every
     * earlier one is seen too), read from the conversation's unread count.
     *
     * @return array{messages: list<array{id: string, from: string, text: string|null, agent: string|null, created_at: string}>, seen_up_to: string|null}
     */
    public function messages(Account $widget, string $token, ?string $after): array
    {
        $visitor = $this->visitor($widget, $token);
        $identity = Identity::query()->where('account_id', $widget->id)->where('external_id', $visitor)->first();
        if ($identity === null) {
            return ['messages' => [], 'seen_up_to' => null];
        }
        $afterAt = $after !== null && Str::isUuid($after) ? ChannelMessage::query()->where('identity_id', $identity->id)->whereKey($after)->value('created_at') : null;
        /** @var list<ChannelMessage> $rows */
        $rows = array_values(ChannelMessage::query()->where('identity_id', $identity->id)
            ->when($afterAt !== null, fn ($q) => $q->whereRaw('(created_at, id) > (?::timestamptz, ?::uuid)', [$afterAt, $after]))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()->all());
        $people = $this->users->find(array_values(array_unique(array_filter(array_map(fn (ChannelMessage $m): ?string => $m->sent_by, $rows)))));
        $seen = ChannelMessage::query()->where('identity_id', $identity->id)->where('direction', 'in')
            ->orderByDesc('created_at')->orderByDesc('id')->offset($this->conversations->unreadForIdentity($identity->id))->limit(1)->value('id');

        return [
            'messages' => array_map(fn (ChannelMessage $m): array => self::visitorMessage($m, $people[$m->sent_by ?? '']['name'] ?? null), array_reverse($rows)),
            'seen_up_to' => $seen === null ? null : (string) $seen,
        ];
    }

    /** @return array{id: string, from: string, text: string|null, agent: string|null, created_at: string} */
    public function send(Account $widget, string $token, string $text, ?string $name, bool $honeypot, string $ip): array
    {
        $visitor = $this->visitor($widget, $token);
        $text = trim($text);
        if ($text === '') {
            throw Problem::invalid(['text' => ['Write something to send.']]);
        }
        if (preg_match_all('#https?://|www\.#i', $text) > self::MAX_LINKS) {
            throw Problem::unprocessable('too-many-links', 'This message has too many links.');
        }
        self::limit("webchat-visitor:{$visitor}", (int) config('channels.webchat.messages_per_minute', 12), 60);
        self::limit("webchat-ip:{$ip}", (int) config('channels.webchat.ip_messages_per_minute', 30), 60);
        self::limit("webchat-widget:{$widget->id}", (int) config('channels.webchat.widget_messages_per_minute', 600), 60);
        if ($honeypot) {
            // a bot filled the hidden field: it looks accepted, nothing is kept
            return ['id' => (string) Str::uuid7(), 'from' => 'visitor', 'text' => $text, 'agent' => null, 'created_at' => now()->toIso8601String()];
        }

        $identity = $this->identity($widget, $visitor, $ip, $name);

        return DB::transaction(function () use ($widget, $identity, $text): array {
            $sent = [];
            // what it sets off (telling whose conversation it is) is kept with it
            $this->jobs->with(function () use ($widget, $identity, $text, &$sent): void {
                $message = ChannelMessage::query()->create([
                    'account_id' => $widget->id, 'identity_id' => $identity->id, 'channel' => Channel::Webchat, 'direction' => 'in', 'type' => 'text',
                    'body' => ['text' => $text], 'status' => 'received', 'created_at' => now(),
                ]);
                Identity::query()->whereKey($identity->id)->update(['last_inbound_at' => $message->created_at, 'updated_at' => now()]);
                $this->inbox->record($widget->workspace_id, [new ChannelActivity($identity->id, Channel::Webchat->value, 'in', $message->created_at->toDateTimeImmutable(), 'text', $text)]);

                $sent[] = self::visitorMessage($message);
            });

            return $sent[0];
        });
    }

    /**
     * "Continue on WhatsApp": a wa.me link to the widget's chat link number, its message carrying a one-off code
     * (`ref: <code>`). When the customer sends it, Click-to-chat records the entry (the chat link's attribution) and the
     * code tells which visitor it was: their identity gets the WhatsApp customer as a suggestion (never linked by itself).
     *
     * @return array{url: string, expires_at: string}
     */
    public function handoff(Account $widget, string $token, string $language, string $ip): array
    {
        $visitor = $this->visitor($widget, $token);
        $linkId = $widget->settings['chat_link_id'] ?? null;
        $link = is_string($linkId) ? ChatLink::query()->whereKey($linkId)->where('active', true)->first() : null;
        $phone = $link === null ? null : $this->numbers->phoneDigits($link->number_id);
        if ($link === null || $phone === null) {
            throw Problem::conflict('handoff-unavailable', 'This chat can\'t continue on WhatsApp.');
        }
        self::limit("webchat-handoff:{$visitor}", 5, 3600);
        $identity = $this->identity($widget, $visitor, $ip, null);
        $handoff = Handoff::query()->create([
            'identity_id' => $identity->id, 'chat_link_id' => $link->id, 'code' => LinkCode::make(),
            'expires_at' => now()->addHours(max(1, (int) config('channels.webchat.handoff_hours', 72))), 'created_at' => now(),
        ]);
        $message = $language === 'en' ? ($link->message['en'] ?? $link->message['ar'] ?? '') : ($link->message['ar'] ?? $link->message['en'] ?? '');
        $url = WhatsAppLink::to($phone, RefToken::append($message, $handoff->code)) ?? throw Problem::conflict('handoff-unavailable', 'This chat can\'t continue on WhatsApp.');

        return ['url' => $url, 'expires_at' => $handoff->expires_at->toIso8601String()];
    }

    /** The workspace's name; the widget's own when that can't be read. */
    private function shopName(Account $widget): string
    {
        $name = Catalog::table('workspaces')->where('id', $widget->workspace_id)->value('name');

        return is_string($name) && trim($name) !== '' ? trim($name) : $widget->name;
    }

    private function visitor(Account $widget, string $token): string
    {
        $visitor = VisitorToken::read(self::secret(), $token, now()->getTimestamp());
        if ($visitor === null || $visitor['widget_id'] !== $widget->id) {
            throw Problem::make(401, 'visitor-token-invalid', 'Open the chat again.');
        }

        return $visitor['visitor_id'];
    }

    private function identity(Account $widget, string $visitor, string $ip, ?string $name): Identity
    {
        $identity = Identity::query()->where('account_id', $widget->id)->where('external_id', $visitor)->first();
        if ($identity !== null) {
            return $identity;
        }
        self::limit("webchat-new:{$ip}", (int) config('channels.webchat.new_visitors_per_hour', 20), 3600);
        $name = $name === null ? null : mb_substr(trim(strip_tags($name)), 0, 80);

        return Identity::query()->firstOrCreate(
            ['account_id' => $widget->id, 'external_id' => $visitor],
            ['channel' => Channel::Webchat, 'name' => $name === '' ? null : $name],
        );
    }

    private static function limit(string $key, int $max, int $seconds): void
    {
        if (RateLimiter::tooManyAttempts($key, max(1, $max))) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Slow down a little.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, $seconds);
    }

    private static function secret(): string
    {
        return hash_hmac('sha256', 'trik-webchat-visitor-v1', (string) config('app.key'));
    }
}
