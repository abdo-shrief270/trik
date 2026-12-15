<?php

declare(strict_types=1);

namespace Modules\Campaigns\Http\Controllers;

use App\Support\Http\CursorPage;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Campaigns\Application\CampaignPresenter;
use Modules\Campaigns\Application\CampaignPreview;
use Modules\Campaigns\Application\Campaigns;
use Modules\Campaigns\Application\CancelCampaign;
use Modules\Campaigns\Application\SendCampaign;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\WhatsApp\Application\OutgoingMessages;

/** Campaigns (#123): drafts, the audience preview, send or schedule, cancel, and the results. */
final class CampaignController
{
    public function index(Request $request, CampaignPresenter $presenter): JsonResponse
    {
        $request->validate(['status' => ['sometimes', Rule::enum(CampaignStatus::class)]]);
        $page = Campaign::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));
        $presented = [];
        foreach ($presenter->many(array_values($page->items())) as $item) {
            $presented[(string) $item['id']] = $item;
        }

        return CursorPage::response($page, fn (Campaign $c): array => $presented[$c->id]);
    }

    public function store(Request $request, Campaigns $campaigns, CampaignPresenter $presenter): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'number_id' => ['required', 'uuid'],
            ...self::templateRules('required'),
        ]);
        /** @var array{name: string, number_id: string, template: array{name: string, language: string, components?: list<array<string, mixed>>}} $data */
        $campaign = $campaigns->create($data, self::userId($request));

        return response()->json(['data' => $presenter->one($campaign)], 201);
    }

    public function show(string $campaign, CampaignPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one(Campaign::query()->findOrFail($campaign))]);
    }

    public function update(Request $request, string $campaign, Campaigns $campaigns, CampaignPresenter $presenter): JsonResponse
    {
        Campaign::query()->findOrFail($campaign);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'number_id' => ['sometimes', 'uuid'],
            ...self::templateRules('sometimes'),
        ]);
        /** @var array{name?: string, number_id?: string, template?: array{name: string, language: string, components?: list<array<string, mixed>>}} $data */
        $updated = $campaigns->update($campaign, $data, self::userId($request));

        return response()->json(['data' => $presenter->one($updated)]);
    }

    public function preview(string $campaign, CampaignPreview $preview): JsonResponse
    {
        return response()->json(['data' => $preview->handle($campaign)]);
    }

    public function send(Request $request, string $campaign, SendCampaign $send, CampaignPresenter $presenter): JsonResponse
    {
        Campaign::query()->findOrFail($campaign);
        $max = max(1, (int) config('campaigns.max_schedule_days', 30));
        $data = $request->validate([
            'schedule_at' => ['sometimes', 'nullable', 'date', 'after:now', 'before:'.now()->addDays($max)->toIso8601String()],
        ]);
        $at = isset($data['schedule_at']) ? CarbonImmutable::parse((string) $data['schedule_at'])->utc() : null;

        return response()->json(['data' => $presenter->one($send->handle($campaign, $at, self::userId($request)))], 202);
    }

    public function cancel(Request $request, string $campaign, CancelCampaign $cancel, CampaignPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one($cancel->handle($campaign, self::userId($request)))]);
    }

    /** Cancels the parts not sent yet of a campaign sent in parts; today's part keeps sending. */
    public function cancelRemaining(Request $request, string $campaign, CancelCampaign $cancel, CampaignPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one($cancel->remaining($campaign, self::userId($request)))]);
    }

    /** @return array<string, list<string>> */
    private static function templateRules(string $presence): array
    {
        $rules = OutgoingMessages::rules();

        return [
            'template' => [$presence, 'array'],
            'template.name' => ['required_with:template', 'string', 'regex:'.OutgoingMessages::TEMPLATE_NAME],
            'template.language' => ['required_with:template', 'string', 'max:16'],
            'template.components' => $rules['template.components'],
            'template.components.*' => $rules['template.components.*'],
            'template.components.*.parameters' => $rules['template.components.*.parameters'],
            'template.components.*.parameters.*' => $rules['template.components.*.parameters.*'],
            'template.components.*.parameters.*.text' => $rules['template.components.*.parameters.*.text'],
        ];
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
