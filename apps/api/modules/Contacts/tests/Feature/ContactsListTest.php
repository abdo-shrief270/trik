<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactProfile;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Orders\Application\CustomerValue;
use Modules\Orders\Application\CustomerValues;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Workspaces\Domain\WorkspaceRole;

/** The contacts list's value summary, flags and filters, and the export's (#555). */
function listOrder(string $ws, string $phone, int $price, string $status, bool $delivered = false, ?int $risk = null): void
{
    inWs($ws, function () use ($phone, $price, $status, $delivered, $risk): void {
        $order = app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, (string) Str::uuid(), '#'.random_int(1000, 99999), $phone, 'Customer',
            new Address(raw: '12 التحرير'), [new OrderItemInput('فستان', 1, $price)], now()->subDay()));
        DB::table('orders_orders')->where('id', $order->id)->update(['status' => $status, 'delivered_at' => $delivered ? now() : null, 'risk_score' => $risk]);
    });
}

/** @return list<string> the phones of a list page */
function listPhones(array $headers, string $query = ''): array
{
    return array_column(inboxAs($headers)->getJson('/v1/contacts?per_page=100'.$query)->assertOk()->json('data'), 'phone');
}

function listContact(string $ws, string $phone): string
{
    return (string) inWs($ws, fn () => DB::table('contacts_contacts')->where('phone', $phone)->value('id'));
}

beforeEach(function (): void {
    config(['contacts.value.regular_orders' => 2, 'contacts.value.vip_orders' => 3, 'contacts.value.vip_value' => 1_000_000,
        'contacts.flags.refusals' => 2, 'contacts.flags.refusal_rate' => 0.5, 'contacts.flags.min_finished' => 2]);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->h = $this->owner['headers'];
    // vip: 3 delivered; regular: 2 delivered; refuser: 2 refused at the door; big: 1 delivered over the vip value;
    // risky: an open order scored 90; newbie: no orders
    foreach (range(1, 3) as $i) {
        listOrder($this->ws, '201000000001', 10_000, 'delivered', true);
    }
    listOrder($this->ws, '201000000002', 10_000, 'delivered', true);
    listOrder($this->ws, '201000000002', 10_000, 'delivered', true);
    listOrder($this->ws, '201000000003', 10_000, 'returned');
    listOrder($this->ws, '201000000003', 10_000, 'returned');
    listOrder($this->ws, '201000000003', 10_000, 'delivered', true);
    listOrder($this->ws, '201000000004', 1_200_000, 'delivered', true);
    listOrder($this->ws, '201000000005', 10_000, 'confirming', risk: 90);
    inWs($this->ws, fn () => app(ContactConsents::class)->grantPhones(['201000000006', '201000000001'], ConsentPurpose::Marketing, ConsentSource::Manual, null, true));
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201000000002'], ConsentPurpose::Utility, ConsentSource::Manual, null));
});

afterEach(fn () => app(TenantContext::class)->forget());

it('gives each contact a compact value and its flags, a fixed number of queries per page', function (): void {
    inboxAs($this->h)->putJson('/v1/contacts/'.listContact($this->ws, '201000000006').'/flag', ['reason' => 'rude'])->assertOk();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $rows = collect(inboxAs($this->h)->getJson('/v1/contacts?per_page=100')->assertOk()->json('data'))->keyBy('phone');

    expect($rows['201000000001']['value'])->toBe(['orders' => 3, 'delivery_success_rate' => 1, 'refusal_rate' => 0, 'tier' => 'vip'])
        ->and($rows['201000000003']['value'])->toEqual(['orders' => 3, 'delivery_success_rate' => 0.333, 'refusal_rate' => 0.667, 'tier' => 'new'])
        ->and($rows['201000000003']['flags'][0])->toMatchArray(['code' => 'refusals', 'source' => 'risk'])
        ->and($rows['201000000006']['value'])->toBe(['orders' => 0, 'delivery_success_rate' => null, 'refusal_rate' => null, 'tier' => 'new'])
        ->and($rows['201000000006']['flags'][0])->toMatchArray(['code' => 'manual', 'reason' => 'rude', 'by' => $this->owner['user']->id])
        ->and($queries)->toBeLessThan(25);
});

it('filters by tier, flag, consent and name, as the profile computes them', function (): void {
    config(['trik.features.risk' => 'all']);
    inboxAs($this->h)->putJson('/v1/contacts/'.listContact($this->ws, '201000000006').'/flag', ['reason' => 'x'])->assertOk();
    inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201000000004')->update(['name' => 'Ahmed Fathy']));

    expect(listPhones($this->h, '&tier=vip'))->toEqualCanonicalizing(['201000000001', '201000000004'])
        ->and(listPhones($this->h, '&tier=regular'))->toBe(['201000000002'])
        ->and(listPhones($this->h, '&tier=new'))->toEqualCanonicalizing(['201000000003', '201000000005', '201000000006'])
        ->and(listPhones($this->h, '&flag=refusals'))->toBe(['201000000003'])
        ->and(listPhones($this->h, '&flag=manual'))->toBe(['201000000006'])
        ->and(listPhones($this->h, '&flag=high_risk_order'))->toBe(['201000000005'])
        ->and(listPhones($this->h, '&flag=any'))->toEqualCanonicalizing(['201000000003', '201000000005', '201000000006'])
        ->and(listPhones($this->h, '&consent[marketing]=granted'))->toEqualCanonicalizing(['201000000001', '201000000006'])
        ->and(listPhones($this->h, '&consent[utility]=revoked'))->toBe(['201000000002'])
        ->and(listPhones($this->h, '&consent[marketing]=none&tier=vip'))->toBe(['201000000004'])
        ->and(listPhones($this->h, '&q=fathy'))->toBe(['201000000004'])
        ->and(listPhones($this->h, '&q=fathy&tier=new'))->toBe([]);

    // the SQL tier is the profile's tier for every customer
    $ids = inWs($this->ws, fn (): array => DB::table('contacts_contacts')->pluck('id', 'phone')->all());
    $values = inWs($this->ws, fn (): array => app(CustomerValues::class)->forContacts(array_values(array_map('strval', $ids))));
    foreach (['new', 'regular', 'vip'] as $tier) {
        $expected = array_keys(array_filter($ids, fn (string $id): bool => ContactProfile::tier($values[$id] ?? new CustomerValue) === $tier));
        expect(listPhones($this->h, "&tier={$tier}"))->toEqualCanonicalizing($expected);
    }

    // the risk feature off: no high-risk flag, so nobody
    config(['trik.features.risk' => 'none']);
    expect(listPhones($this->h, '&flag=high_risk_order'))->toBe([]);

    inboxAs($this->h)->getJson('/v1/contacts?tier=gold')->assertUnprocessable();
    inboxAs($this->h)->getJson('/v1/contacts?flag=nice')->assertUnprocessable();
    inboxAs($this->h)->getJson('/v1/contacts?consent[marketing]=maybe')->assertUnprocessable();
    inboxAs($this->h)->getJson('/v1/contacts?consent[sms]=granted')->assertUnprocessable();
});

it('masks phones and keeps phone-prefix search to those who see them; never shows another workspace', function (): void {
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    expect(listPhones($marketer['headers'], '&tier=vip'))->each->toContain('•');
    inboxAs($marketer['headers'])->getJson('/v1/contacts?q=2010000')->assertOk()->assertJsonCount(0, 'data'); // names only: digits unmask nothing

    $other = ownerWithWorkspace('Elsewhere');
    listOrder($other['workspace'], '201000000009', 10_000, 'delivered', true);
    expect(listPhones($other['headers'], '&tier=new'))->toBe(['201000000009'])->and(listPhones($this->h))->not->toContain('201000000009');
});

it('exports with the same filters', function (): void {
    Storage::fake('local');
    Notification::fake();
    $id = inboxAs([...$this->h, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/v1/contacts/exports', ['tier' => 'vip', 'consent' => ['marketing' => 'granted']])->assertStatus(202)->json('data.id');
    $csv = inboxAs($this->h)->get("/v1/contacts/exports/{$id}/download")->assertOk()->streamedContent();
    expect(substr_count($csv, "\n"))->toBe(2)->and($csv)->toContain('201000000001')->not->toContain('201000000004');

    inboxAs([...$this->h, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/contacts/exports', ['flag' => 'bad'])->assertUnprocessable();
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    inboxAs([...$marketer['headers'], 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/contacts/exports', ['tier' => 'vip'])->assertForbidden();
});

it('pages a filtered list of 50,000 contacts quickly', function (): void {
    inWs($this->ws, function (): void {
        DB::statement('insert into contacts_contacts (id, workspace_id, phone, name, created_at, updated_at)
            select uuidv7(), ?::uuid, (201100000000 + g)::text, \'Customer \' || g, now() - make_interval(secs => g), now() from generate_series(1, 50000) g', [$this->ws]);
        // 60,000 orders: most customers one delivered order, every 50th a vip (3 delivered), every 97th refused twice
        DB::statement("insert into orders_orders (id, workspace_id, contact_id, source, number, status, total, customer_phone, placed_at, delivered_at, created_at, updated_at)
            select uuidv7(), c.workspace_id, c.id, 'shopify', 'S' || g || '-' || k, case when g % 97 = 0 then 'returned' else 'delivered' end, 10000, c.phone, now(),
                   case when g % 97 = 0 then null else now() end, now(), now()
            from (select id, workspace_id, phone, (phone::bigint - 201100000000)::int as g from contacts_contacts where workspace_id = ?::uuid and phone like '2011%') c
            cross join generate_series(1, 3) k
            where k = 1 or (k <= 3 and (c.g % 50 = 0 or c.g % 97 = 0))", [$this->ws]);
    });
    $times = [];
    foreach (['&tier=vip', '&tier=regular', '&tier=new', '&flag=refusals', '&flag=any', '&consent[marketing]=granted', '&consent[marketing]=none', '&tier=new&consent[utility]=none', '&q=Customer 4999'] as $filter) {
        $started = microtime(true);
        $page = inboxAs($this->h)->getJson('/v1/contacts?per_page=50'.$filter)->assertOk();
        $times[$filter] = round((microtime(true) - $started) * 1000);
        expect($page->json('data'))->not->toBeEmpty();
    }
    fwrite(STDERR, 'contacts list, 50,000 contacts, ms per page: '.json_encode($times).PHP_EOL);
    expect(max($times))->toBeLessThan(3000);
});
