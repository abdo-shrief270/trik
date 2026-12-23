<?php

declare(strict_types=1);

namespace Modules\Orders\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Orders\ConfirmationLadders;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Orders\Application\BoardFilters;
use Modules\Orders\Application\OrderPresenter;
use Modules\Orders\Domain\BoardStage;
use Modules\Orders\Infrastructure\Models\Order;

/**
 * The confirmation board (#107): one column at a time (paged, oldest waiting first), with the
 * counts of every column under the same filters in one grouped query.
 */
final class BoardController
{
    public function index(Request $request, OrderPresenter $presenter, BoardFilters $filters, ConfirmationLadders $ladders): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['stage' => ['sometimes', Rule::enum(BoardStage::class)], ...BoardFilters::rules()]);
        $userId = $request->user()?->getAuthIdentifier();
        $wanted = $filters->normalize($data, is_string($userId) ? $userId : null);
        $filtered = fn (): Builder => $filters->apply(Order::query(), $wanted);
        $stage = BoardStage::tryFrom($request->string('stage', BoardStage::New->value)->toString()) ?? BoardStage::New;

        $counts = array_fill_keys(array_map(fn (BoardStage $s): string => $s->value, BoardStage::cases()), 0);
        foreach ($filtered()->toBase()->selectRaw('stage, count(*) as n')->groupBy('stage')->get() as $row) {
            $counts[(string) $row->stage] = (int) $row->n;
        }

        // the ones waiting longest first; done columns newest first
        $done = in_array($stage, [BoardStage::Confirmed, BoardStage::Cancelled], true);
        $page = $filtered()
            ->where('stage', $stage->value)
            ->orderBy('placed_at', $done ? 'desc' : 'asc')
            ->orderBy('id', $done ? 'desc' : 'asc')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['placed_at' => 'datetime', 'id' => 'uuid']));

        /** @var list<Order> $orders */
        $orders = array_values($page->items());
        $shown = array_combine(array_map(fn (Order $o): string => $o->id, $orders), $presenter->many($orders));
        $steps = $ladders->forOrders(array_map(fn (Order $o): string => $o->id, $orders)); // one query for the page
        $now = now();

        $response = CursorPage::response($page, fn (Order $o): array => [
            ...$shown[$o->id],
            // the ageing timer: how long it has waited in this column
            'waiting_seconds' => (int) ($o->needs_call_at ?? $o->placed_at)->diffInSeconds($now, true),
            'ladder' => $steps[$o->id] ?? null,
        ]);

        return $response->setData([...(array) $response->getData(true), 'counts' => $counts, 'stage' => $stage->value]);
    }
}
