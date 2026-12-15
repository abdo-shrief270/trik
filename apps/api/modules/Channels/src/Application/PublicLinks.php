<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Sharding\ShardRouter;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Campaigns\Application\CampaignDirectory;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Domain\PersonalToken;
use Modules\Channels\Domain\RefToken;
use Modules\Channels\Domain\Visit;
use Modules\Channels\Domain\WhatsAppLink;
use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\Channels\Infrastructure\Models\TrackedLink;
use Modules\Channels\Infrastructure\Models\WebsiteButton;
use Modules\Contacts\Application\ContactDirectory;
use Modules\WhatsApp\Application\NumberDirectory;

/**
 * The public side of click-to-chat, before any workspace is known: a code is routed to its workspace through the
 * narrow definer function (ids only, on each shard), then everything runs inside that workspace. Unknown codes,
 * disabled links, a suspended workspace or a disconnected number all answer null (the caller shows the same not-found
 * page: nothing tells them apart). A chat link always goes to wa.me with the workspace's own number; a tracked link to
 * the URL the seller saved; nothing in the request chooses where.
 */
final class PublicLinks
{
    public function __construct(
        private readonly ShardRouter $router,
        private readonly TenantContext $tenant,
        private readonly NumberDirectory $numbers,
        private readonly ContactDirectory $contacts,
        private readonly CampaignDirectory $campaigns,
    ) {}

    /** The wa.me address of a chat link, after counting the click (`via`: link, qr, button). */
    public function chat(string $code, string $via, Visit $visit): ?string
    {
        $route = LinkCode::valid($code) ? $this->route('chat', $code) : null;
        if ($route === null) {
            return null;
        }

        return $this->tenant->run($route['workspace_id'], function () use ($route, $via, $visit): ?string {
            $link = ChatLink::query()->whereKey($route['link_id'])->where('active', true)->first();
            $phone = $link === null ? null : $this->numbers->phoneDigits($link->number_id);
            if ($link === null || $phone === null) {
                return null;
            }
            if ($visit->person) {
                $this->click(['chat_link_id' => $link->id, 'campaign_id' => $link->campaign_id, 'via' => $via], $visit);
            }
            $message = $visit->language === 'en'
                ? ($link->message['en'] ?? $link->message['ar'] ?? '')
                : ($link->message['ar'] ?? $link->message['en'] ?? '');

            return WhatsAppLink::to($phone, RefToken::append($message, $link->code));
        });
    }

    /**
     * The URL of a campaign's tracked link (`<code><token>`), after recording who clicked. Only once the campaign has
     * started: a draft's links lead nowhere, so the short domain can't be used as a redirect to any URL before
     * WhatsApp has sent the messages that carry them.
     */
    public function tracked(string $path, Visit $visit): ?string
    {
        $code = substr($path, 0, LinkCode::LENGTH);
        $token = substr($path, LinkCode::LENGTH);
        if (! LinkCode::valid($code) || ($token !== '' && strlen($token) !== PersonalToken::LENGTH)) {
            return null;
        }
        $route = $this->route('tracked', $code);
        if ($route === null) {
            return null;
        }

        return $this->tenant->run($route['workspace_id'], function () use ($route, $token, $visit): ?string {
            $link = TrackedLink::query()->find($route['link_id']);
            if ($link === null || ($this->campaigns->find($link->campaign_id)['started_at'] ?? null) === null) {
                return null;
            }
            if ($visit->person) {
                $phone = $token === '' ? null : PersonalToken::read($link->secret(), $token);
                $contactId = $phone === null ? null : $this->contacts->idForPhone($phone);
                DB::transaction(function () use ($link, $contactId, $visit): void {
                    $this->click(['tracked_link_id' => $link->id, 'campaign_id' => $link->campaign_id, 'contact_id' => $contactId, 'via' => 'link'], $visit);
                    if ($contactId !== null) {
                        DB::table('channels_touches')->insert([
                            'id' => (string) Str::uuid7(), 'workspace_id' => $link->workspace_id, 'contact_id' => $contactId, 'kind' => 'campaign_click',
                            'tracked_link_id' => $link->id, 'campaign_id' => $link->campaign_id, 'at' => now(), 'created_at' => now(),
                        ]);
                    }
                });
            }

            return $link->url;
        });
    }

    /**
     * The website button's settings for its script, or null when there is nothing to draw.
     *
     * @return array{url: string, position: string, colour: string, greeting: array{ar: string|null, en: string|null}, language: string}|null
     */
    public function button(string $key): ?array
    {
        $route = LinkCode::valid($key, WebsiteButtons::KEY_LENGTH) ? $this->route('button', $key) : null;
        if ($route === null) {
            return null;
        }

        return $this->tenant->run($route['workspace_id'], function () use ($route): ?array {
            $button = WebsiteButton::query()->where('enabled', true)->first();
            $link = ChatLink::query()->whereKey($route['link_id'])->where('active', true)->first();
            if ($button === null || $link === null || $this->numbers->phoneDigits($link->number_id) === null) {
                return null;
            }

            return [
                'url' => ChatLinkPresenter::shortUrl('c/'.$link->code.'?v=b'),
                'position' => $button->position,
                'colour' => $button->colour,
                'greeting' => ['ar' => $button->greeting['ar'] ?? null, 'en' => $button->greeting['en'] ?? null],
                'language' => $button->language,
            ];
        });
    }

    /** @return array{workspace_id: string, link_id: string}|null */
    private function route(string $kind, string $code): ?array
    {
        $row = $this->router->first("channels.{$kind}:{$code}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, link_id from channels_link_route(?, ?)', [$kind, $code]));
        if ($row === null || WorkspaceStatus::suspended((string) $row->workspace_id)) {
            return null;
        }

        return ['workspace_id' => (string) $row->workspace_id, 'link_id' => (string) $row->link_id];
    }

    /** @param array<string, string|null> $row */
    private function click(array $row, Visit $visit): void
    {
        DB::table('channels_clicks')->insert([
            'id' => (string) Str::uuid7(),
            'workspace_id' => $this->tenant->require(),
            'visitor' => $visit->visitor,
            'created_at' => now(),
            ...$row,
        ]);
    }
}
