<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Domain\AdSourceUrl;
use Modules\Inbox\Application\ConversationReader;

/** Where a conversation's customer came from (#139, #243): their newest chat link or ad entry. */
final class ConversationSources
{
    public function __construct(private readonly ConversationReader $conversations, private readonly TenantContext $tenant) {}

    /**
     * @return array<string, mixed>|null null when nothing is known
     *
     * @throws ModelNotFoundException<Model> for a conversation not of this workspace
     */
    public function forConversation(string $conversationId): ?array
    {
        $contactId = $this->conversations->contactOf($conversationId)
            ?? throw new ModelNotFoundException;

        return $this->forContact($contactId);
    }

    /** @return array<string, mixed>|null */
    public function forContact(string $contactId): ?array
    {
        $row = DB::selectOne(
            "select t.kind, t.at, t.campaign_id, t.ad, l.id as link_id, l.name as link_name, l.source as link_source
             from channels_touches t left join channels_chat_links l on l.id = t.chat_link_id and l.workspace_id = t.workspace_id
             where t.workspace_id = ?::uuid and t.contact_id = ? and t.kind in ('chat_link', 'ad') order by t.at desc limit 1",
            [$this->tenant->require(), $contactId],
        );
        if ($row === null) {
            return null;
        }
        $ad = $row->ad === null ? null : json_decode((string) $row->ad, true);

        return [
            'kind' => (string) $row->kind,
            'at' => CarbonImmutable::parse((string) $row->at)->utc()->toIso8601String(),
            'chat_link' => $row->link_id === null ? null : ['id' => (string) $row->link_id, 'name' => (string) $row->link_name, 'source' => $row->link_source],
            'campaign_id' => $row->campaign_id,
            'ad' => is_array($ad) ? [
                'source_type' => $ad['source_type'] ?? null,
                'source_id' => $ad['source_id'] ?? null,
                'source_url' => AdSourceUrl::https($ad['source_url'] ?? null),
                'headline' => $ad['headline'] ?? null,
            ] : null,
        ];
    }
}
