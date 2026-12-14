<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;

/** Creating and editing campaigns (drafts). The template is checked against the number each time it changes. */
final class Campaigns
{
    public function __construct(
        private readonly CampaignTemplates $templates,
        private readonly CampaignLifecycle $lifecycle,
        private readonly NumberDirectory $numbers,
    ) {}

    /**
     * @param  array{name: string, number_id: string, template: array{name: string, language: string, components?: list<array<string, mixed>>}}  $data
     *
     * @throws Problem
     */
    public function create(array $data, ?string $actorId): Campaign
    {
        $components = array_values($data['template']['components'] ?? []);
        $category = $this->checkTemplate($data['number_id'], new TemplateMessage($data['template']['name'], $data['template']['language'], $components));

        $campaign = new Campaign;
        $campaign->forceFill([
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

        DB::transaction(function () use ($campaign, $actorId): void {
            $campaign->save();
            $this->lifecycle->record($campaign, 'created', $actorId, ['template' => $campaign->template_name, 'category' => $campaign->template_category]);
        });

        return $campaign;
    }

    /**
     * Drafts only (409 campaign-state otherwise).
     *
     * @param  array{name?: string, number_id?: string, template?: array{name: string, language: string, components?: list<array<string, mixed>>}}  $data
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
        if (isset($data['number_id']) || isset($data['template'])) {
            $numberId = $data['number_id'] ?? $current->number_id;
            $name = $data['template']['name'] ?? $current->template_name;
            $language = $data['template']['language'] ?? $current->template_language;
            $components = isset($data['template']) ? array_values($data['template']['components'] ?? []) : array_values($current->template_components);
            // outside the transaction: the provider may be asked (NumberTemplates' time budget)
            $changes += [
                'number_id' => $numberId,
                'template_name' => $name,
                'template_language' => $language,
                'template_components' => $components,
                'template_category' => $this->checkTemplate($numberId, new TemplateMessage($name, $language, $components)),
            ];
        }

        return DB::transaction(function () use ($campaignId, $changes, $actorId): Campaign {
            $campaign = $this->lifecycle->lock($campaignId) ?? throw Problem::notFound();
            if ($campaign->status !== CampaignStatus::Draft) {
                throw CampaignLifecycle::wrongState($campaign);
            }
            if ($changes !== []) {
                $campaign->forceFill([...$changes, 'updated_by' => $actorId])->save();
                $this->lifecycle->record($campaign, 'updated', $actorId, ['fields' => array_keys($changes)]);
            }

            return $campaign;
        });
    }

    /** @throws Problem */
    private function checkTemplate(string $numberId, TemplateMessage $message): string
    {
        // the number exists in this workspace and is connected: 422 on the field otherwise (never another workspace's)
        if (! $this->numbers->isActive($numberId)) {
            throw Problem::invalid(['number_id' => ['Pick a connected WhatsApp number of this workspace.']]);
        }

        return $this->templates->check($numberId, $message);
    }
}
