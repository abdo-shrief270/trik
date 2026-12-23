<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Contacts\Application\ContactMerges;
use Modules\Contacts\Application\CrmPresenter;
use Modules\Contacts\Application\Duplicates;
use Modules\Contacts\Application\Jobs\ScanDuplicates;
use Modules\Contacts\Infrastructure\Models\Contact;
use stdClass;

/** Duplicate customers (#273, #236): suggested pairs, the scan, a customer's candidates, merge and undo. */
final class DuplicateController
{
    /** Suggested pairs, best first (`status`: open by default, dismissed, merged), with each tab's total and the last scan. */
    public function index(Request $request, CrmPresenter $presenter, Duplicates $duplicates): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['open', 'dismissed', 'merged'])]]);
        $page = DB::table('contacts_duplicates')->where('workspace_id', app(TenantContext::class)->require())
            ->where('status', $data['status'] ?? 'open')
            ->orderByDesc('score')->orderBy('id')
            ->cursorPaginate(CursorPage::perPage($request), ['id', 'contact_a', 'contact_b', 'reasons', 'score', 'status', 'found_at', 'decided_at'],
                cursor: CursorPage::cursor($request, ['score' => 'int', 'id' => 'uuid']));
        $ids = [];
        foreach ($page->items() as $row) {
            array_push($ids, (string) $row->contact_a, (string) $row->contact_b);
        }
        $customers = $presenter->customers($ids);

        $response = CursorPage::response($page, fn (stdClass $r): array => [
            'id' => (string) $r->id,
            'contacts' => [$customers[(string) $r->contact_a] ?? ['id' => (string) $r->contact_a, 'name' => null, 'phone' => null],
                $customers[(string) $r->contact_b] ?? ['id' => (string) $r->contact_b, 'name' => null, 'phone' => null]],
            'reasons' => json_decode((string) $r->reasons, true) ?: [],
            'score' => (int) $r->score,
            'status' => (string) $r->status,
            'found_at' => CrmPresenter::at($r->found_at),
            'decided_at' => CrmPresenter::at($r->decided_at),
        ]);
        /** @var array{data: list<array<string, mixed>>, meta: array<string, mixed>} $body */
        $body = $response->getData(true);

        return $response->setData([...$body, 'meta' => [...$body['meta'], ...$duplicates->overview()]]);
    }

    /** Queues a scan of the workspace (one at a time; at most one every 10 minutes). */
    public function scan(): JsonResponse
    {
        $ws = app(TenantContext::class)->require();
        if (! Cache::add('contacts-duplicate-scan:'.$ws, true, 600)) {
            throw Problem::make(429, 'scan-recently', 'A scan ran in the last 10 minutes. Its results are in the list.', ['retry_after' => 600]);
        }
        ScanDuplicates::dispatch($ws);

        return response()->json(['data' => ['queued' => true]], 202);
    }

    public function dismiss(Request $request, string $pair, Duplicates $duplicates): Response
    {
        $duplicates->dismiss($pair, self::userId($request));

        return response()->noContent();
    }

    /** One customer's possible duplicates now. */
    public function forContact(string $contact, Duplicates $duplicates, CrmPresenter $presenter): JsonResponse
    {
        $found = $duplicates->forContact(self::contact($contact));
        $customers = $presenter->customers(array_column($found, 'contact_id'));

        return response()->json(['data' => array_map(fn (array $f): array => [
            'contact' => $customers[$f['contact_id']] ?? ['id' => $f['contact_id'], 'name' => null, 'phone' => null],
            'reasons' => $f['reasons'],
            'score' => $f['score'],
        ], $found)]);
    }

    /** Merges `source_id` into this customer, who keeps their phone; undo within the window. */
    public function merge(Request $request, string $contact, ContactMerges $merges): JsonResponse
    {
        $data = $request->validate(['source_id' => ['required', 'uuid']]);
        $target = self::contact($contact);
        $merge = $merges->merge($target->id, $data['source_id'], self::userId($request));

        return response()->json(['data' => [
            'id' => $merge['id'],
            'target_id' => $merge['target_id'],
            'source_id' => $merge['source_id'],
            'undo_until' => $merge['undo_until']->utc()->toIso8601String(),
        ]], 201);
    }

    /** The workspace's merges, newest first (`?before=` the last id of the previous page). */
    public function merges(Request $request, ContactMerges $merges): JsonResponse
    {
        $data = $request->validate(['before' => ['sometimes', 'uuid'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $limit = (int) ($data['per_page'] ?? 25);
        $rows = $merges->recent($data['before'] ?? null, $limit + 1);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return response()->json(['data' => $rows, 'meta' => ['next_before' => $more ? $rows[count($rows) - 1]['id'] : null]]);
    }

    public function undo(Request $request, string $merge, ContactMerges $merges): Response
    {
        $merges->undo($merge, self::userId($request));

        return response()->noContent();
    }

    private static function contact(string $id): Contact
    {
        return (Str::isUuid($id) ? Contact::query()->find($id) : null) ?? throw Problem::notFound();
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
