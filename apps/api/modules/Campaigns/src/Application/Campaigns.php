<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Channels\Application\TrackedLinks;
use Modules\Contacts\Application\Segments;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Template;

/** Creating and editing campaigns (drafts). The template is checked against the number each time it changes. */
final class Campaigns
{
    public function __construct(
        private readonly CampaignTemplates $templates,
        private readonly CampaignLifecycle $lifecycle,
        private readonly NumberDirectory $numbers,
        private readonly TrackedLinks $links,
        private readonly Segments $segments,
    ) {}

    /**
     * @param  array{name: string, number_id: string, segment_id?: string|null, template: array{name: string, language: string, components?: list<array<string, mixed>>}, tracked_links?: list<array{url: string, place: string, position: int}>}  $data
     *
     * @throws Problem
     */
    public function create(array $data, ?string $actorId): Campaign
    {
        $components = array_values($data['template']['components'] ?? []);
        $template = $this->checkTemplate($data['number_id'], new TemplateMessage($data['template']['name'], $data['template']['language'], $components));
        $category = strtolower($template->category);
        $links = $data['tracked_links'] ?? [];
        if ($links !== []) {
            $this->links->validate($links, $this->templates->withComponents($data['number_id'], new TemplateMessage($data['template']['name'], $data['template']['language'], $components), $template), $components);
        }

        $segmentId = $this->segment($data['segment_id'] ?? null);
        $campaign = new Campaign;
        $campaign->forceFill([
            'segment_id' => $segmentId,
            'id' => (string) Str::uuid7(),
            'name' => $data['name'],
            'number_id' => $data['number_id'],
            'template_name' => $data['template']['name'],
            'template_language' => $data['template']['language'],
            'template_category' => $category,
            'template_components' => $components,
            'status' => CampaignStatus::Draft,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);

        DB::transaction(function () use ($campaign, $actorId, $links): void {
            $campaign->save();
            $this->links->replace($campaign->id, $links);
            $this->lifecycle->record($campaign, 'created', $actorId, ['template' => $campaign->template_name, 'category' => $campaign->template_category]);
        });

        return $campaign->refresh(); // with the database's defaults: the answer has every field, as a later read does
    }

    /**
     * Drafts only (409 campaign-state otherwise).
     *
     * @param  array{name?: string, number_id?: string, segment_id?: string|null, template?: array{name: string, language: string, components?: list<array<string, mixed>>}, tracked_links?: list<array{url: string, place: string, position: int}>}  $data
     *
     * @throws Problem
     */
    public function update(string $campaignId, array $data, ?string $actorId): Campaign
    {
        $current = Campaign::query()->findOrFail($campaignId);
        if ($current->status !== CampaignStatus::Draft) {
            throw CampaignLifecycle::wrongState($current);
        }

        $changes = [];
        if (isset($data['name'])) {
            $changes['name'] = $data['name'];
        }
        if (array_key_exists('segment_id', $data) && $data['segment_id'] !== $current->segment_id) {
            $changes['segment_id'] = $this->segment($data['segment_id']);
        }
        $links = $data['tracked_links'] ?? null;
        if (isset($data['number_id']) || isset($data['template']) || $links !== null) {
            $numberId = $data['number_id'] ?? $current->number_id;
            $name = $data['template']['name'] ?? $current->template_name;
            $language = $data['template']['language'] ?? $current->template_language;
            $components = isset($data['template']) ? array_values($data['template']['components'] ?? []) : array_values($current->template_components);
            // outside the transaction: the provider may be asked (NumberTemplates' time budget)
            $template = $this->checkTemplate($numberId, new TemplateMessage($name, $language, $components));
            // the links must still fit the (new) template: the current ones when none are given
            $check = $links ?? array_map(fn (array $l): array => ['url' => $l['url'], 'place' => $l['place'], 'position' => $l['position']], $this->links->forCampaigns([$current->id])[$current->id]);
            if ($check !== []) {
                $this->links->validate($check, $this->templates->withComponents($numberId, new TemplateMessage($name, $language, $components), $template), $components);
            }
            if (isset($data['number_id']) || isset($data['template'])) {
                $changes += [
                    'number_id' => $numberId,
                    'template_name' => $name,
                    'template_language' => $language,
                    'template_components' => $components,
                    'template_category' => strtolower($template->category),
                ];
            }
        }

        return DB::transaction(function () use ($campaignId, $changes, $actorId, $links): Campaign {
            $campaign = $this->lifecycle->lock($campaignId) ?? throw Problem::notFound();
            if ($campaign->status !== CampaignStatus::Draft) {
                throw CampaignLifecycle::wrongState($campaign);
            }
            if ($links !== null) {
                $this->links->replace($campaign->id, $links);
            }
            if ($changes !== [] || $links !== null) {
                $campaign->forceFill([...$changes, 'updated_by' => $actorId])->save();
                $this->lifecycle->record($campaign, 'updated', $actorId, ['fields' => [...array_keys($changes), ...($links !== null ? ['tracked_links'] : [])]]);
            }

            return $campaign;
        });
    }

    /**
     * The audience's segment (#124): one of this workspace's segments (422 on the field otherwise, never another
     * workspace's), and only where segments are rolled out (the `crm` feature).
     *
     * @throws Problem
     */
    private function segment(?string $segmentId): ?string
    {
        if ($segmentId === null) {
            return null;
        }
        if (! Features::enabled('crm', app(TenantContext::class)->require()) || ! $this->segments->exists($segmentId)) {
            throw Problem::invalid(['segment_id' => ['Pick one of this workspace\'s segments.']]);
        }

        return $segmentId;
    }

    /** @throws Problem */
    private function checkTemplate(string $numberId, TemplateMessage $message): Template
    {
        // the number exists in this workspace and is connected: 422 on the field otherwise (never another workspace's)
        if (! $this->numbers->isActive($numberId)) {
            throw Problem::invalid(['number_id' => ['Pick a connected WhatsApp number of this workspace.']]);
        }

        return $this->templates->approved($numberId, $message);
    }
}
