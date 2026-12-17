<?php

declare(strict_types=1);

namespace Modules\Campaigns\Http\PublicApi;

use App\Support\Developer\PublicInput;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Campaigns\Application\CampaignLifecycle;
use Modules\Campaigns\Application\CampaignPresenter;
use Modules\Campaigns\Application\SendCampaign;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;

/**
 * Campaigns through the public API (#284): list and read (`campaigns:read`), and start a draft made in the app, now or
 * at a time (`campaigns:write`). Starting runs every check the app's Send runs (the template, the billing limit, the
 * daily broadcast limit, consent and quiet hours as it sends). Creating and editing campaigns stays in the app.
 */
final class PublicCampaignsController
{
    public function index(Request $request, CampaignPresenter $presenter): JsonResponse
    {
        $in = PublicInput::query($request, ['status' => ['sometimes', 'in:'.implode(',', array_map(fn (CampaignStatus $s): string => $s->value, CampaignStatus::cases()))]]);
        $page = Campaign::query()->when(isset($in['status']), fn ($q) => $q->where('status', $in['status']))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));
        /** @var list<Campaign> $items */
        $items = array_values($page->items());
        $rows = $presenter->many($items);

        return response()->json(['data' => $rows, 'meta' => ['next_cursor' => $page->nextCursor()?->encode(), 'prev_cursor' => $page->previousCursor()?->encode(), 'per_page' => $page->perPage()]]);
    }

    public function show(string $campaign, CampaignPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one(self::find($campaign))]);
    }

    public function start(Request $request, string $campaign, SendCampaign $send, CampaignPresenter $presenter): JsonResponse
    {
        $model = self::find($campaign);
        $max = max(1, (int) config('campaigns.max_schedule_days', 30));
        $data = PublicInput::validate($request->all(), [
            'schedule_at' => ['sometimes', 'nullable', 'date', 'after:now', 'before:'.now()->addDays($max)->toIso8601String()],
        ], ['schedule_at']);
        if (PublicInput::caller($request)->sandbox) {
            if ($model->status !== CampaignStatus::Draft) {
                throw CampaignLifecycle::wrongState($model);
            }

            return response()->json(['data' => [...$presenter->one($model), 'sandbox' => true]], 202);
        }
        $at = isset($data['schedule_at']) ? CarbonImmutable::parse((string) $data['schedule_at'])->utc() : null;

        return response()->json(['data' => $presenter->one($send->handle($model->id, $at, null))], 202);
    }

    private static function find(string $id): Campaign
    {
        return Campaign::query()->whereKey($id)->first() ?? throw Problem::notFound();
    }
}
