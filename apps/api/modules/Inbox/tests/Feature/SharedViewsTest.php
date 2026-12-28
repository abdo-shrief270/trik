<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\SavedView;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderView;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/*
 * Saved views shared with the team: the inbox's, and those of the orders list and the confirmation board, by the same rules.
 */
beforeEach(function (): void {
    config(['trik.features.risk' => 'all', 'trik.features.profit' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Views Store');
    $this->ws = $this->owner['workspace'];
    $this->mona = teammate($this->ws, WorkspaceRole::Agent);
    $this->karim = teammate($this->ws, WorkspaceRole::Agent);
});

function viewsAs(array $who, string $method, string $path, array $body = []): TestResponse
{
    app(PermissionGate::class)->forget();

    return inboxAs($who['headers'])->json($method, "/v1/{$path}", $body);
}

/** Takes somebody out of the workspace, as the team page does. */
function leaves(string $ws, array $who): void
{
    WorkspaceMember::query()->where('workspace_id', $ws)->where('user_id', $who['user']->id)->delete();
    app(PermissionGate::class)->forget();
}

dataset('lists', [
    'the inbox' => ['inbox/views', '', ['assignee' => 'me', 'channel' => 'whatsapp'], ['unread' => true]],
    'the orders' => ['order-views', 'orders', ['governorate' => 'C,GZ', 'placed' => 'today', 'needs_address_fix' => true], ['status' => 'confirming']],
    'the board' => ['order-views', 'board', ['stage' => 'needs_call', 'owner' => 'me', 'risk' => 'high,medium', 'min_total' => 50000], ['governorate' => 'none']],
]);

it('shares a view with the team, and only its author changes it', function (string $path, string $kind, array $filters, array $others): void {
    $at = $kind === '' ? $path : "{$path}?kind={$kind}";
    $extra = $kind === '' ? [] : ['kind' => $kind];
    $private = viewsAs($this->mona, 'POST', $path, ['name' => 'Mine', 'filters' => $filters, ...$extra])->assertCreated()
        ->assertJsonPath('data.shared', false)->assertJsonPath('data.mine', true)->assertJsonPath('data.can_change', true)->assertJsonPath('data.can_delete', true)->json('data');
    $shared = viewsAs($this->mona, 'POST', $path, ['name' => 'For all', 'filters' => $filters, 'shared' => true, ...$extra])->assertCreated()->json('data');
    expect($shared)->toMatchArray(['shared' => true, 'mine' => true, 'author_id' => $this->mona['user']->id, 'author_left' => false, 'usable' => true])
        ->and($shared['filters'])->toEqual($filters);

    viewsAs($this->karim, 'POST', $path, ['name' => 'A of Karim', 'filters' => $others, ...$extra])->assertCreated();
    // his own first, then the team's: never her private one
    $seen = viewsAs($this->karim, 'GET', $at)->assertOk()->json('data');
    expect(array_column($seen, 'name'))->toBe(['A of Karim', 'For all'])
        ->and($seen[1])->toMatchArray(['mine' => false, 'can_change' => false, 'can_delete' => false, 'author_left' => false, 'usable' => true, 'author_id' => $this->mona['user']->id])
        ->and($seen[1]['filters'])->toEqual($filters); // `me` stays `me`: whoever opens it

    foreach ([$this->karim, $this->owner] as $somebody) { // the owner neither
        viewsAs($somebody, 'PATCH', "{$path}/{$shared['id']}", ['name' => 'Taken'])->assertForbidden()->assertJsonPath('code', 'not-your-view');
        viewsAs($somebody, 'PATCH', "{$path}/{$private['id']}", ['name' => 'Taken'])->assertNotFound();
        viewsAs($somebody, 'DELETE', "{$path}/{$private['id']}")->assertNotFound();
    }
    viewsAs($this->karim, 'DELETE', "{$path}/{$shared['id']}")->assertForbidden()->assertJsonPath('code', 'not-your-view');
    viewsAs($this->mona, 'PATCH', "{$path}/{$shared['id']}", ['filters' => $others, 'name' => ' New '])->assertOk()->assertJsonPath('data.name', 'New')->assertJsonPath('data.shared', true);
    viewsAs($this->mona, 'PATCH', "{$path}/{$shared['id']}", ['shared' => false])->assertOk()->assertJsonPath('data.shared', false);
    expect(array_column(viewsAs($this->karim, 'GET', $at)->json('data'), 'name'))->toBe(['A of Karim']);
    viewsAs($this->mona, 'PATCH', "{$path}/{$private['id']}", ['shared' => true])->assertOk();
    viewsAs($this->mona, 'DELETE', "{$path}/{$private['id']}")->assertNoContent();

    // another workspace: neither seen, changed nor deleted
    viewsAs($this->mona, 'PATCH', "{$path}/{$shared['id']}", ['shared' => true])->assertOk();
    $stranger = ownerWithWorkspace('Strangers');
    expect(viewsAs($stranger, 'GET', $at)->assertOk()->json('data'))->toBe([]);
    viewsAs($stranger, 'PATCH', "{$path}/{$shared['id']}", ['name' => 'x'])->assertNotFound();
    viewsAs($stranger, 'DELETE', "{$path}/{$shared['id']}")->assertNotFound();
})->with('lists');

it('keeps a shared view when its author leaves, for whoever manages the team to take over', function (string $path, string $kind, array $filters): void {
    $at = $kind === '' ? $path : "{$path}?kind={$kind}";
    $extra = $kind === '' ? [] : ['kind' => $kind];
    foreach (['Shared' => true, 'Other' => true, 'Private' => false] as $name => $shared) {
        $id[$name] = viewsAs($this->mona, 'POST', $path, ['name' => $name, 'filters' => $filters, 'shared' => $shared, ...$extra])->assertCreated()->json('data.id');
    }
    leaves($this->ws, $this->mona);

    $agent = viewsAs($this->karim, 'GET', $at)->assertOk()->json('data');
    expect(array_column($agent, 'name'))->toBe(['Other', 'Shared'])->and($agent[0])->toMatchArray(['author_left' => true, 'can_change' => false, 'can_delete' => false]);
    viewsAs($this->karim, 'PATCH', "{$path}/{$id['Shared']}", ['name' => 'x'])->assertForbidden();
    viewsAs($this->karim, 'DELETE', "{$path}/{$id['Shared']}")->assertForbidden();

    expect(viewsAs($this->owner, 'GET', $at)->json('data.0'))->toMatchArray(['author_left' => true, 'can_change' => true, 'can_delete' => true, 'mine' => false]);
    viewsAs($this->owner, 'PATCH', "{$path}/{$id['Private']}", ['name' => 'x'])->assertNotFound(); // hers alone, still
    viewsAs($this->owner, 'DELETE', "{$path}/{$id['Other']}")->assertNoContent();
    viewsAs($this->owner, 'PATCH', "{$path}/{$id['Shared']}", ['name' => 'Kept'])->assertOk()->assertJsonPath('data.mine', true)->assertJsonPath('data.author_left', false);
    expect(viewsAs($this->karim, 'GET', $at)->json('data.0'))->toMatchArray(['name' => 'Kept', 'author_id' => $this->owner['user']->id, 'author_left' => false]);
})->with('lists');

it('lets owners and admins delete a shared view while its author is still there, and says so in the audit log', function (string $path, string $kind, array $filters): void {
    $at = $kind === '' ? $path : "{$path}?kind={$kind}";
    $save = fn (string $name, bool $shared): string => viewsAs($this->mona, 'POST', $path, ['name' => $name, 'filters' => $filters, 'shared' => $shared, ...($kind === '' ? [] : ['kind' => $kind])])->assertCreated()->json('data.id');
    [$first, $second, $own, $private] = [$save('A bad name', true), $save('Clutter', true), $save('Her own', true), $save('Private', false)];
    $admin = teammate($this->ws, WorkspaceRole::Admin);
    $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);

    foreach ([$this->owner, $admin] as $who) {
        expect(viewsAs($who, 'GET', $at)->assertOk()->json('data.0'))->toMatchArray(['mine' => false, 'can_change' => false, 'can_delete' => true, 'author_left' => false]);
        viewsAs($who, 'PATCH', "{$path}/{$first}", ['shared' => false])->assertForbidden()->assertJsonPath('code', 'not-your-view'); // deleting is all
        viewsAs($who, 'DELETE', "{$path}/{$private}")->assertNotFound();
    }
    expect(viewsAs($supervisor, 'GET', $at)->json('data.0.can_delete'))->toBeFalse();
    viewsAs($supervisor, 'DELETE', "{$path}/{$first}")->assertForbidden()->assertJsonPath('code', 'not-your-view');
    viewsAs(ownerWithWorkspace('Strangers'), 'DELETE', "{$path}/{$first}")->assertNotFound();

    viewsAs($this->owner, 'DELETE', "{$path}/{$first}")->assertNoContent();
    viewsAs($admin, 'DELETE', "{$path}/{$second}")->assertNoContent();
    viewsAs($admin, 'DELETE', "{$path}/{$second}")->assertNotFound();
    viewsAs($this->mona, 'DELETE', "{$path}/{$own}")->assertNoContent(); // her own: nothing to tell
    expect(array_column(viewsAs($this->mona, 'GET', $at)->json('data'), 'name'))->toBe(['Private']);

    $action = $kind === '' ? 'inbox.view_deleted' : 'orders.view_deleted';
    $written = collect(viewsAs($this->owner, 'GET', 'workspace/audit')->assertOk()->json('data'))->where('action', $action)->values();
    expect($written)->toHaveCount(2)->and($written->pluck('data.name')->sort()->values()->all())->toBe(['A bad name', 'Clutter'])
        ->and($written->pluck('data.author_id')->unique()->all())->toBe([$this->mona['user']->id]);
})->with('lists');

it('limits how many views the team shares, and how many each person keeps', function (string $path, string $kind, array $filters): void {
    $extra = $kind === '' ? [] : ['kind' => $kind];
    $class = $kind === '' ? SavedView::class : OrderView::class;
    inWs($this->ws, function () use ($class, $extra): void {
        foreach (range(1, 50) as $i) {
            $class::query()->create([...$extra, 'user_id' => $i <= 19 ? $this->mona['user']->id : (string) Str::uuid7(), 'name' => "v{$i}", 'filters' => [], 'shared' => true]);
        }
    });
    viewsAs($this->mona, 'POST', $path, ['name' => 'One more', 'filters' => $filters, 'shared' => true, ...$extra])->assertUnprocessable()->assertJsonPath('code', 'too-many-shared-views');
    $id = viewsAs($this->mona, 'POST', $path, ['name' => 'My 20th', 'filters' => $filters, ...$extra])->assertCreated()->json('data.id');
    viewsAs($this->mona, 'PATCH', "{$path}/{$id}", ['shared' => true])->assertUnprocessable()->assertJsonPath('code', 'too-many-shared-views');
    viewsAs($this->mona, 'POST', $path, ['name' => 'My 21st', 'filters' => $filters, ...$extra])->assertUnprocessable()->assertJsonPath('code', 'too-many-views');
    viewsAs($this->mona, 'POST', $path, ['name' => 'V1', 'filters' => $filters, ...$extra])->assertUnprocessable();
    // one shared already can still be changed
    $first = inWs($this->ws, fn () => $class::query()->where('name', 'v1')->value('id'));
    viewsAs($this->mona, 'PATCH', "{$path}/{$first}", ['filters' => $filters])->assertOk();
    viewsAs($this->mona, 'PATCH', "{$path}/{$id}", ['name' => 'V2'])->assertConflict()->assertJsonPath('code', 'view-exists');
    // each list has its own
    viewsAs($this->mona, 'POST', $kind === '' ? 'order-views' : 'inbox/views', ['name' => 'v1', 'filters' => [], 'shared' => true])->assertCreated();
})->with('lists');

it('never shares a search', function (): void {
    viewsAs($this->mona, 'POST', 'inbox/views', ['name' => 'Hana', 'filters' => ['q' => 'Hana'], 'shared' => true])->assertUnprocessable()->assertJsonPath('code', 'search-not-shareable');
    $id = viewsAs($this->mona, 'POST', 'inbox/views', ['name' => 'Hana', 'filters' => ['q' => 'Hana']])->assertCreated()->json('data.id');
    viewsAs($this->mona, 'PATCH', "inbox/views/{$id}", ['shared' => true])->assertUnprocessable()->assertJsonPath('code', 'search-not-shareable');
    $shared = viewsAs($this->mona, 'POST', 'inbox/views', ['name' => 'All', 'filters' => [], 'shared' => true])->assertCreated()->json('data.id');
    viewsAs($this->mona, 'PATCH', "inbox/views/{$shared}", ['filters' => ['q' => '01012345678']])->assertUnprocessable();
    foreach (['q' => 'Hana', 'phone' => '0101234', 'contact_id' => (string) Str::uuid7(), 'anything' => 1] as $key => $value) {
        viewsAs($this->mona, 'POST', 'order-views', ['name' => 'x', 'filters' => [$key => $value]])->assertUnprocessable();
    }
});

it('gives a shared view to nobody who may not ask its question', function (): void {
    // conversations by order, opened by somebody who sees chats only
    $chat = inWs($this->ws, fn () => Conversation::factory()->create(['contact_id' => Order::factory()->create(['status' => OrderStatus::Confirming])->contact_id])->id);
    viewsAs($this->owner, 'POST', 'inbox/views', ['name' => 'To confirm', 'filters' => ['order' => 'awaiting_confirmation'], 'shared' => true])->assertCreated();
    viewsAs($this->owner, 'POST', 'inbox/views', ['name' => 'Whose?', 'filters' => ['assignee' => 'me'], 'shared' => true])->assertCreated();
    viewsAs($this->owner, 'POST', 'order-views', ['name' => 'At a loss', 'filters' => ['profit' => 'loss'], 'shared' => true])->assertCreated()->assertJsonPath('data.usable', true);
    $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Chat only', 'permissions' => ['inbox.conversations.view']]));
    inWs($this->ws, fn () => WorkspaceMember::query()->where('user_id', $this->karim['user']->id)->update(['role' => 'custom', 'custom_role_id' => $role->id]));

    $views = collect(viewsAs($this->karim, 'GET', 'inbox/views')->assertOk()->json('data'))->keyBy('name');
    expect($views['To confirm']['usable'])->toBeFalse()->and($views['Whose?']['usable'])->toBeTrue();
    // opening it anyway asks the list under his own permissions; `me` is him, not the author
    viewsAs($this->karim, 'GET', 'inbox/conversations?'.http_build_query($views['To confirm']['filters']))->assertForbidden();
    inWs($this->ws, fn () => Conversation::query()->whereKey($chat)->update(['assignee_id' => $this->owner['user']->id]));
    expect(viewsAs($this->karim, 'GET', 'inbox/conversations?'.http_build_query($views['Whose?']['filters']))->assertOk()->json('data'))->toBe([])
        ->and(viewsAs($this->owner, 'GET', 'inbox/conversations?assignee=me')->json('data'))->toHaveCount(1);

    // orders' views need the orders; profit in one needs the profit
    foreach (['GET', 'POST'] as $method) {
        viewsAs($this->karim, $method, 'order-views', ['name' => 'x', 'filters' => []])->assertForbidden();
    }
    expect(viewsAs($this->mona, 'GET', 'order-views')->assertOk()->json('data.0.usable'))->toBeFalse();
    viewsAs($this->mona, 'GET', 'orders?profit=loss')->assertForbidden();
});

it('checks the filters of an orders view like the list and the board do', function (string $kind, array $filters): void {
    viewsAs($this->mona, 'POST', 'order-views', ['name' => 'x', 'kind' => $kind, 'filters' => $filters])->assertUnprocessable();
})->with([
    'a governorate nobody knows' => ['orders', ['governorate' => 'C,XX']],
    'a status' => ['orders', ['status' => 'lost']],
    'the board\'s filter in the list' => ['orders', ['risk' => 'high']],
    'the list\'s filter in the board' => ['board', ['courier' => 'bosta']],
    'an owner' => ['board', ['owner' => 'me,unassigned']],
    'a stage' => ['board', ['stage' => 'nowhere']],
    'two ways to say when' => ['orders', ['placed' => 'today', 'placed_from' => '2026-01-01']],
    'two ways to say when, on the board' => ['board', ['placed' => 'today', 'placed_to' => '2026-01-01']],
    'another when' => ['board', ['placed' => 'tomorrow']],
    'another list' => ['campaigns', []],
]);

it('takes a name teammates can read in their menu, and nothing that hides or turns it', function (string $path): void {
    foreach (["a\0b", "two\nlines", "x\u{202E}gnp.exe", "\u{2066}x", "\u{7F}x"] as $bad) {
        viewsAs($this->mona, 'POST', $path, ['name' => $bad, 'filters' => []])->assertUnprocessable()->assertJsonValidationErrorFor('name');
    }
    $id = viewsAs($this->mona, 'POST', $path, ['name' => 'للتأكيد النهاردة 👩‍💻', 'filters' => []])->assertCreated()->assertJsonPath('data.name', 'للتأكيد النهاردة 👩‍💻')->json('data.id');
    viewsAs($this->mona, 'PATCH', "{$path}/{$id}", ['name' => "a\tb"])->assertUnprocessable();
})->with(['inbox/views', 'order-views']);

it('refuses a search the database can\'t keep', function (): void {
    viewsAs($this->mona, 'POST', 'inbox/views', ['name' => 'x', 'filters' => ['q' => "ha\0na"]])->assertUnprocessable()->assertJsonValidationErrorFor('filters.q');
});

it('says that a view of a Gulf region is not usable once the Gulf is off', function (): void {
    config(['trik.features.gulf' => 'all']);
    viewsAs($this->mona, 'POST', 'order-views', ['name' => 'Riyadh', 'filters' => ['governorate' => 'C,SA-01'], 'shared' => true])->assertCreated()->assertJsonPath('data.usable', true);
    viewsAs($this->mona, 'POST', 'order-views', ['name' => 'Cairo', 'filters' => ['governorate' => 'C,none'], 'shared' => true])->assertCreated();
    config(['trik.features.gulf' => 'none']);
    $views = collect(viewsAs($this->karim, 'GET', 'order-views')->assertOk()->json('data'))->pluck('usable', 'name');
    expect($views->all())->toBe(['Cairo' => true, 'Riyadh' => false]);
    viewsAs($this->karim, 'GET', 'orders?governorate=C,SA-01')->assertUnprocessable();
});
