<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Application\WorkspaceCountries;
use Modules\Addresses\Domain\Address;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Application\WorkspaceLocale;

/*
 * Recording orders in bulk (a webhook drain, a store backfill) reads the workspace's country once per request or job,
 * not once per order (review follow-up of #590): WorkspaceCountries, scoped and keyed by workspace.
 */

function settingsOrder(string $ws, string $id, string $phone = '01012345678', string $raw = '12 شارع التحرير الدقي'): Order
{
    return inWs($ws, fn (): Order => app(RecordOrder::class)->handle(
        new OrderInput(OrderSource::Shopify, $id, '#'.$id, $phone, 'Mona', new Address(raw: $raw), [new OrderItemInput('فستان', 1, 90000)], now()),
    ));
}

/** @return list<string> the queries $fn ran on the workspace's connection that read the workspaces table */
function workspacesReads(string $ws, callable $fn): array
{
    return inWs($ws, function () use ($fn): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fn();
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $q): bool => str_contains($q, '"workspaces"'))->values()->all();
        DB::disableQueryLog();

        return $queries;
    });
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    config(['trik.features.gulf' => 'all']);
    $this->ws = ownerWithWorkspace('Cairo Shop')['workspace'];
});

it('reads the workspace\'s country once, not once per recorded order', function (): void {
    // RecordOrder's own reads: what other modules do on OrderChanged is theirs to measure
    Event::fake([OrderChanged::class]);
    settingsOrder($this->ws, 'W-0'); // the first order of the job reads it (and warms the feature cache)

    // ten more, half of them from Gulf numbers (the store's country is needed for the address too): no read at all
    $reads = workspacesReads($this->ws, function (): void {
        foreach (range(1, 10) as $i) {
            settingsOrder($this->ws, "W-{$i}", $i % 2 === 0 ? '966512345678' : '01012345678');
        }
    });

    expect($reads)->toBe([])
        ->and(inWs($this->ws, fn () => Order::query()->count()))->toBe(11);
});

it('follows a country change at once, and never mixes two workspaces up', function (): void {
    $gulf = ownerWithWorkspace('Dubai Shop')['workspace'];
    app(WorkspaceLocale::class)->update($gulf, ['country' => 'AE'], null);

    expect(settingsOrder($this->ws, 'X-1', '0501234567')->customer_phone)->toBe('20501234567')
        ->and(settingsOrder($gulf, 'Y-1', '0501234567')->customer_phone)->toBe('971501234567')
        ->and(settingsOrder($this->ws, 'X-2', '0501234567')->customer_phone)->toBe('20501234567');

    // the store moves to Saudi Arabia in the same request: the next order already uses it
    app(WorkspaceLocale::class)->update($this->ws, ['country' => 'SA'], null);
    expect(settingsOrder($this->ws, 'X-3', '0512345678')->customer_phone)->toBe('966512345678')
        ->and(app(WorkspaceCountries::class)->of($this->ws))->toBe('SA')
        ->and(app(WorkspaceCountries::class)->of($gulf))->toBe('AE');
});

it('lives for one request or job only (Octane, queue workers)', function (): void {
    $first = app(WorkspaceCountries::class);
    expect(app(WorkspaceCountries::class))->toBe($first);

    app()->forgetScopedInstances(); // what Octane does after a request and the worker before a job
    expect(app(WorkspaceCountries::class))->not->toBe($first);
});

it('gives the same calling code as the workspace settings for every country', function (string $country): void {
    if ($country !== 'EG') {
        app(WorkspaceLocale::class)->update($this->ws, ['country' => $country], null);
    }
    expect(app(WorkspaceCountries::class)->callingCode($this->ws))->toBe(app(WorkspaceLocale::class)->callingCode($this->ws))
        ->and(app(WorkspaceCountries::class)->callingCode(null))->toBe(app(WorkspaceLocale::class)->callingCode(null));
})->with(['EG', 'SA', 'AE', 'KW', 'QA', 'BH', 'OM']);
