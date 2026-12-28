<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Domain\WorkspaceRole;

function branchOrder(string $ws, Address $address, string $id, string $phone = '01012345678'): Order
{
    return inWs($ws, fn (): Order => app(RecordOrder::class)->handle(
        new OrderInput(OrderSource::Shopify, $id, '#'.$id, $phone, 'Mona', $address, [new OrderItemInput('فستان', 1, 90000)], now()),
    ));
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->team = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'Giza desk'])->assertCreated()->json('data.id');
});

it('keeps branches with the places they serve, validated and without overlaps', function (): void {
    $giza = inboxAs($this->owner['headers'])->postJson('/v1/team/branches', [
        'name' => 'Giza', 'team_id' => $this->team, 'regions' => ['GZ'], 'districts' => ['C.maadi'],
    ])->assertCreated()->assertJsonPath('data.regions', ['GZ'])->assertJsonPath('data.districts', ['C.maadi'])->assertJsonPath('data.fallback', false)->json('data.id');

    // codes are checked against the address data (Egypt and the Gulf)
    inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'X', 'regions' => ['XX']])->assertUnprocessable()->assertJsonValidationErrors(['regions.0']);
    inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'X', 'districts' => ['C.nowhere']])->assertUnprocessable()->assertJsonValidationErrors(['districts.0']);
    inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'Riyadh', 'regions' => ['SA-01']])->assertCreated();
    // one place, one branch
    inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'Other', 'regions' => ['GZ']])->assertUnprocessable()->assertJsonPath('code', 'branch-overlap');
    inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'Giza', 'regions' => ['ALX']])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    // one fallback
    inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'Cairo', 'regions' => ['C'], 'fallback' => true])->assertCreated();
    inboxAs($this->owner['headers'])->patchJson("/v1/team/branches/{$giza}", ['fallback' => true])->assertJsonPath('data.fallback', true);
    expect(collect(inboxAs($this->owner['headers'])->getJson('/v1/team/branches')->assertOk()->json('data'))->where('fallback', true)->count())->toBe(1);

    // another workspace's team is not a team here
    $other = ownerWithWorkspace('Other');
    $foreignTeam = inboxAs($other['headers'])->postJson('/v1/team/teams', ['name' => 'Theirs'])->assertCreated()->json('data.id');
    inboxAs($this->owner['headers'])->patchJson("/v1/team/branches/{$giza}", ['team_id' => $foreignTeam])->assertUnprocessable()->assertJsonValidationErrors(['team_id']);
    // and another workspace's branch is not found
    inboxAs($other['headers'])->patchJson("/v1/team/branches/{$giza}", ['name' => 'Mine'])->assertNotFound();
    inboxAs($other['headers'])->deleteJson("/v1/team/branches/{$giza}")->assertNotFound();
    inboxAs($other['headers'])->getJson('/v1/team/branches')->assertOk()->assertJsonCount(0, 'data');

    // agents see them, only managers change them; all audited
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/team/branches')->assertOk()->assertJsonCount(3, 'data');
    inboxAs($agent['headers'])->postJson('/v1/team/branches', ['name' => 'Mine'])->assertForbidden();
    inboxAs($agent['headers'])->deleteJson("/v1/team/branches/{$giza}")->assertForbidden();
    inboxAs($this->owner['headers'])->deleteJson("/v1/team/branches/{$giza}")->assertNoContent();
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'like', 'branch.%')->orderBy('created_at')->orderBy('id')->pluck('action')->all()))
        ->toBe(['branch.created', 'branch.created', 'branch.created', 'branch.updated', 'branch.deleted']);
});

it('is behind the branches flag', function (): void {
    config(['trik.features.branches' => 'none']);
    inboxAs($this->owner['headers'])->getJson('/v1/team/branches')->assertNotFound();
    inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'Giza'])->assertNotFound();
});

it('routes an order to the branch serving its district, else its governorate, else the fallback', function (): void {
    $h = $this->owner['headers'];
    $giza = inboxAs($h)->postJson('/v1/team/branches', ['name' => 'Giza', 'team_id' => $this->team, 'regions' => ['GZ']])->json('data.id');
    $dokki = inboxAs($h)->postJson('/v1/team/branches', ['name' => 'Dokki', 'districts' => ['GZ.dokki']])->json('data.id');

    $byDistrict = branchOrder($this->ws, new Address(raw: '12 شارع التحرير، الدقي عمارة 5'), 'B-1');
    $byRegion = branchOrder($this->ws, new Address(governorate: Governorate::Giza, area: 'الهرم', street: 'فيصل', building: '3'), 'B-2');
    $none = branchOrder($this->ws, new Address(governorate: Governorate::Alexandria, area: 'سموحة', street: 'x', building: '1'), 'B-3');
    expect([$byDistrict->branch_id, $byRegion->branch_id, $none->branch_id])->toBe([$dokki, $giza, null]);

    $cairo = inboxAs($h)->postJson('/v1/team/branches', ['name' => 'Main', 'fallback' => true])->json('data.id');
    expect(branchOrder($this->ws, new Address(governorate: Governorate::Alexandria, area: 'سموحة', street: 'x', building: '2'), 'B-4')->branch_id)->toBe($cairo);

    // the orders list filters by branch, and the funnel groups by it
    inboxAs($h)->getJson("/v1/orders?branch_id={$giza}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.branch_id', $giza);
    $groups = collect(inboxAs($h)->getJson('/v1/analytics/funnel?by=branch')->assertOk()->json('data.groups'))->pluck('stages.placed', 'key');
    expect($groups[$giza])->toBe(1)->and($groups[$dokki])->toBe(1)->and($groups[$cairo])->toBe(1);

    // the flag off: nothing routed
    config(['trik.features.branches' => 'none']);
    expect(branchOrder($this->ws, new Address(governorate: Governorate::Giza, area: 'الهرم', street: 'فيصل', building: '9'), 'B-5')->branch_id)->toBeNull();
});

it('counts the orders of each branch under the other filters, and names the branches in the funnel\'s spreadsheet', function (): void {
    $h = $this->owner['headers'];
    $giza = inboxAs($h)->postJson('/v1/team/branches', ['name' => 'فرع الجيزة', 'regions' => ['GZ']])->json('data.id');
    $cairo = inboxAs($h)->postJson('/v1/team/branches', ['name' => '=Cairo', 'regions' => ['C']])->json('data.id');
    foreach ([[Governorate::Giza, 'C-1'], [Governorate::Giza, 'C-2'], [Governorate::Cairo, 'C-3'], [Governorate::Alexandria, 'C-4']] as [$place, $id]) {
        branchOrder($this->ws, new Address(governorate: $place, area: 'x', street: 'y', building: '1'), $id);
    }
    $counts = fn (string $query = ''): array => inboxAs($h)->getJson('/v1/orders/counts'.$query)->assertOk()->json('data');
    $by = fn (array $data): array => array_column($data['branch'], 'count', 'branch_id');

    // the order without a branch is in the total and in no branch
    expect($counts()['total'])->toBe(4)->and($by($counts()))->toEqualCanonicalizing([$giza => 2, $cairo => 1]);
    // its own numbers don't follow the branch filter, the others do; an id in capitals is the same branch
    foreach ([$giza, strtoupper($giza)] as $id) {
        $chosen = $counts('?branch_id='.$id);
        expect($chosen['total'])->toBe(2)->and($by($chosen))->toHaveCount(2)->toMatchArray([$giza => 2, $cairo => 1])
            ->and($chosen['governorate'])->toBe([['code' => 'GZ', 'count' => 2]]);
    }
    expect($by($counts('?governorate=C')))->toBe([$cairo => 1]);
    // another workspace's branch is nobody's here, and theirs shows no branch of ours
    $other = ownerWithWorkspace('Other Store');
    expect(inboxAs($other['headers'])->getJson('/v1/orders/counts?branch_id='.$giza)->assertOk()->json('data'))->toMatchArray(['total' => 0, 'branch' => []]);

    $csv = inboxAs($h)->get('/v1/analytics/exports/funnel?by=branch')->assertOk()->getContent();
    expect($csv)->toContain('فرع الجيزة')->toContain("'=Cairo") // a name is never a formula
        ->not->toContain($giza)->not->toContain($cairo);
    // a marketer reads the reports but not the branches: the same rows, without the names
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    inboxAs($marketer['headers'])->getJson('/v1/team/branches')->assertForbidden();
    expect(inboxAs($marketer['headers'])->get('/v1/analytics/exports/funnel?by=branch')->assertOk()->getContent())
        ->toContain($giza)->not->toContain('فرع الجيزة')->not->toContain('=Cairo');
});

it("sends the customer's next conversation to their branch's team", function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'Giza', 'team_id' => $this->team, 'regions' => ['GZ']])->assertCreated();
    branchOrder($this->ws, new Address(governorate: Governorate::Giza, area: 'الهرم', street: 'فيصل', building: '3'), 'B-1', '01012345678');

    $number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    deliver($number, customerWrites(from: '201012345678', id: 'wamid.B1'));
    deliver($number, customerWrites(from: '201098765432', id: 'wamid.B2')); // no order: no branch

    inWs($this->ws, function (): void {
        $routed = Conversation::query()->whereIn('contact_id', DB::table('contacts_contacts')->where('phone', '201012345678')->select('id'))->sole();
        $other = Conversation::query()->whereIn('contact_id', DB::table('contacts_contacts')->where('phone', '201098765432')->select('id'))->sole();
        expect($routed->team_id)->toBe($this->team)->and($other->team_id)->toBeNull()
            ->and(DB::table('team_assignment_events')->where('conversation_id', $routed->id)->value('reason'))->toBe('branch');
    });
});
