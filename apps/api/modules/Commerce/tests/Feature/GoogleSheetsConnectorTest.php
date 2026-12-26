<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\Jobs\SyncGoogleSheet;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Sheets\FakeSheetsClient;
use Modules\Commerce\Infrastructure\Sheets\GoogleSheetsClient;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/ConsentHelpers.php';

const SHEET_ID = '1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcdEFG';
const SHEET_COLUMNS = ['order_number' => 'A', 'status' => 'B', 'customer_name' => 'C', 'phone' => 'D', 'total' => 'E'];

/** Connects Google (the fake's consent page answers at once) and returns the new store. */
function sheetsConnected(array $owner): Store
{
    $response = inboxAs($owner['headers'])->postJson('/v1/commerce/sheets/connect')->assertOk();
    keepConsentCookie($response, BrowserBinding::SHEETS); // the same browser comes back from Google
    $url = $response->json('data.authorize_url');
    app('auth')->forgetGuards();
    $back = test()->flushHeaders()->get((string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url((string) $back, PHP_URL_QUERY), $q);
    expect($q['sheets'] ?? null)->toBe('connected');

    return inWs($owner['workspace'], fn () => Store::query()->findOrFail($q['store']));
}

function sheetOrder(string $ws, string $number, string $currency = 'EGP', int $price = 47500): Order
{
    return inWs($ws, fn (): Order => app(RecordOrder::class)->handle(new OrderInput(
        OrderSource::Shopify, 'S-'.$number, $number, '01012345678', 'Mona Adel', new Address(raw: '12 شارع التحرير', governorate: null),
        [new OrderItemInput('Linen dress', 2, $price)], now(), currency: $currency,
    )));
}

function syncSheet(Store $store): void
{
    app(TenantContext::class)->run($store->workspace_id, function () use ($store): void {
        SyncGoogleSheet::dispatch($store->workspace_id, $store->id);
    });
}

beforeEach(function (): void {
    config([
        'trik.features.commerce' => 'all', 'trik.features.commerce_sheets' => 'all', 'commerce.sheets.driver' => 'fake',
        'app.url' => 'https://api.trik.test', 'app.frontend_url' => 'https://app.trik.test',
    ]);
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
    FakeSheetsClient::seed(SHEET_ID, 'Laila orders', ['Orders' => []]);
});

it('connects Google, sets up the sheet with a header row, and is for store managers only', function (): void {
    $store = sheetsConnected($this->owner);
    expect($store->platform->value)->toBe('sheets');

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->postJson('/v1/commerce/sheets/connect')->assertForbidden();
    inboxAs($agent['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", ['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'columns' => SHEET_COLUMNS])->assertForbidden();
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", ['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'columns' => SHEET_COLUMNS])->assertNotFound();

    // the backfill button explains what to do first
    inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$store->id}/backfill", [], ['Idempotency-Key' => 'k-'.uniqid()])
        ->assertConflict()->assertJsonPath('code', 'sheet-not-set-up');

    inboxAs($this->owner['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", [
        'spreadsheet' => 'https://docs.google.com/spreadsheets/d/'.SHEET_ID.'/edit#gid=0', 'sheet' => 'Orders', 'columns' => SHEET_COLUMNS, 'language' => 'en',
    ])->assertOk()
        ->assertJsonPath('data.sheet.spreadsheet_id', SHEET_ID)->assertJsonPath('data.sheet.title', 'Laila orders')
        ->assertJsonPath('data.sheet.language', 'en')->assertJsonPath('data.url', 'https://docs.google.com/spreadsheets/d/'.SHEET_ID)
        ->assertJsonMissingPath('data.access_token');

    expect(FakeSheetsClient::sheets(SHEET_ID)['Orders'][0])->toBe(['Order', 'Status', 'Customer', 'Phone', 'Total']);
});

it('refuses bad set-ups in plain words', function (): void {
    $store = sheetsConnected($this->owner);
    $put = fn (array $body) => inboxAs($this->owner['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", [...['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'columns' => SHEET_COLUMNS], ...$body]);

    $put(['spreadsheet' => 'not a link'])->assertUnprocessable();
    $put(['columns' => ['order_number' => 'A']])->assertUnprocessable(); // the status column is required
    $put(['columns' => ['order_number' => 'A', 'status' => 'A']])->assertUnprocessable(); // two fields in one column
    $put(['columns' => [...SHEET_COLUMNS, 'password' => 'F']])->assertUnprocessable();
    $put(['sheet' => 'Nope'])->assertUnprocessable()->assertJsonPath('code', 'sheet-not-found');
    $put(['spreadsheet' => 'missing0123456789012345678901234567'])->assertUnprocessable()->assertJsonPath('code', 'sheet-not-found');
    $put(['spreadsheet' => 'denied01234567890123456789012345678'])->assertUnprocessable()->assertJsonPath('code', 'sheet-access-denied');

    // one spreadsheet, one store
    $put([])->assertOk();
    $second = sheetsConnected($this->owner);
    inboxAs($this->owner['headers'])->putJson("/v1/commerce/stores/{$second->id}/sheet", ['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'columns' => SHEET_COLUMNS])
        ->assertConflict()->assertJsonPath('code', 'store-connected-elsewhere');
});

it('writes a dinar order with its three decimals', function (): void {
    $store = sheetsConnected($this->owner);
    inboxAs($this->owner['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", ['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'columns' => SHEET_COLUMNS])->assertOk();
    $this->travel(2)->seconds();
    sheetOrder($this->ws, '#2001', 'KWD', 12_345);
    sheetOrder($this->ws, '#2002', 'SAR', 4_950);
    syncSheet($store);

    expect(array_column(FakeSheetsClient::sheets(SHEET_ID)['Orders'], 4))->toBe(['الإجمالي', '24.690 KWD', '99.00 SAR']);
});

it('writes new orders, follows status changes both ways, and keeps a person\'s edit over Trik\'s', function (): void {
    $store = sheetsConnected($this->owner);
    inboxAs($this->owner['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", ['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'columns' => SHEET_COLUMNS])->assertOk();
    $this->travel(2)->seconds();

    $a = sheetOrder($this->ws, '#1001');
    $b = sheetOrder($this->ws, '#1002');
    syncSheet($store);

    $rows = FakeSheetsClient::sheets(SHEET_ID)['Orders'];
    expect($rows[0])->toBe(['رقم الطلب', 'الحالة', 'اسم العميل', 'الموبايل', 'الإجمالي'])
        ->and($rows[1])->toBe(['#1001', 'جديد', 'Mona Adel', '+201012345678', '950.00 EGP'])
        ->and($rows[2][0])->toBe('#1002')
        ->and(count($rows))->toBe(3);

    // Trik confirms #1001: the sheet follows
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($a->id, OrderStatus::Confirmed, null, 'agent'));
    syncSheet($store);
    expect(FakeSheetsClient::sheets(SHEET_ID)['Orders'][1][1])->toBe('مؤكد');

    // a person cancels #1002 in the sheet ("canceled", in English): Trik follows, with the reason on the timeline
    FakeSheetsClient::seed(SHEET_ID, 'Laila orders', ['Orders' => [...array_slice($rows, 0, 2), ['#1002', 'canceled', 'Mona Adel', '+201012345678', '950.00 EGP']]]);
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($a->id, OrderStatus::Confirmed, null, 'agent')); // no-op for #1001
    syncSheet($store);
    expect(inWs($this->ws, fn () => Order::query()->findOrFail($b->id)->status))->toBe(OrderStatus::Cancelled);

    // nonsense in a cell is reported, not applied
    $rows = FakeSheetsClient::sheets(SHEET_ID)['Orders'];
    $rows[1][1] = 'maybe tomorrow';
    FakeSheetsClient::seed(SHEET_ID, 'Laila orders', ['Orders' => $rows]);
    syncSheet($store);
    inboxAs($this->owner['headers'])->getJson('/v1/commerce/stores')->assertOk()
        ->assertJsonPath('data.0.health.last_error', 'sheet-invalid-status')->assertJsonPath('data.0.health.last_error_detail', '#1001');
    expect(inWs($this->ws, fn () => Order::query()->findOrFail($a->id)->status))->toBe(OrderStatus::Confirmed);
});

it('syncs on schedule, only where the flag is on', function (): void {
    if (secondShardIsConfigured()) {
        $this->markTestSkipped('Covered on one shard: the command reads on the owner connection.');
    }
    // the command reads across workspaces on the owner connection: here the test's own connection as the owner role,
    // so it sees this test's uncommitted rows (as Billing's cycle test does)
    DB::statement('set local role '.DB::selectOne('select session_user as u')->u);
    config(['shards.shards' => [1 => ['app' => 'pgsql', 'owner' => 'pgsql']]]);
    $store = sheetsConnected($this->owner);
    inboxAs($this->owner['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", ['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'columns' => SHEET_COLUMNS])->assertOk();
    $this->travel(10)->minutes();
    sheetOrder($this->ws, '#2001');

    config(['trik.features.commerce_sheets' => 'none']);
    Artisan::call('commerce:sheets-sync');
    expect(count(FakeSheetsClient::sheets(SHEET_ID)['Orders']))->toBe(1);

    config(['trik.features.commerce_sheets' => 'all']);
    Artisan::call('commerce:sheets-sync');
    expect(FakeSheetsClient::sheets(SHEET_ID)['Orders'][1][0])->toBe('#2001');
});

it('says when Google Sheets is not set up on the server, and when the seller says no', function (): void {
    config(['commerce.sheets.driver' => 'google', 'commerce.sheets.client_id' => null, 'commerce.sheets.client_secret' => null]);
    inboxAs($this->owner['headers'])->postJson('/v1/commerce/sheets/connect')->assertStatus(503)->assertJsonPath('code', 'sheets-not-configured');

    config(['commerce.sheets.driver' => 'fake']);
    $response = inboxAs($this->owner['headers'])->postJson('/v1/commerce/sheets/connect');
    keepConsentCookie($response, BrowserBinding::SHEETS);
    $url = $response->json('data.authorize_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    app('auth')->forgetGuards();
    $this->flushHeaders()->get('/webhooks/google/oauth/callback?'.http_build_query(['state' => $q['state'], 'error' => 'access_denied']))
        ->assertRedirect('https://app.trik.test/settings/stores?sheets_error=denied');
    $this->flushHeaders()->get('/webhooks/google/oauth/callback?'.http_build_query(['state' => $q['state'], 'code' => 'fake-x']))
        ->assertRedirect('https://app.trik.test/settings/stores?sheets_error=expired');
});

it('binds the Google sign-in to the browser that started it: a forwarded link connects nothing (#564 review)', function (): void {
    $start = function (): array {
        $response = inboxAs($this->owner['headers'])->postJson('/v1/commerce/sheets/connect')->assertOk();
        $nonce = keepConsentCookie($response, BrowserBinding::SHEETS);

        return [(string) parse_url((string) $response->json('data.authorize_url'), PHP_URL_PATH).'?'.parse_url((string) $response->json('data.authorize_url'), PHP_URL_QUERY), $nonce];
    };

    // forwarded: whoever approves in their own browser lands on the error page, and the attempt is over
    [$callback, $nonce] = $start();
    $page = browserWith()->get($callback)->assertForbidden();
    expect($page->getContent())->toContain('Nothing was connected');
    browserWith([BrowserBinding::name(BrowserBinding::SHEETS) => $nonce])->get($callback)
        ->assertRedirect('https://app.trik.test/settings/stores?sheets_error=expired');

    // expired, even in the right browser
    [$callback] = $start();
    $this->travel(11)->minutes();
    $this->get($callback)->assertRedirect('https://app.trik.test/settings/stores?sheets_error=expired');
    $this->travelBack();

    // the same browser connects, once; the store shows the Google account that approved
    [$callback] = $start();
    $done = $this->get($callback)->assertRedirectContains('sheets=connected');
    expect($done->getCookie(BrowserBinding::name(BrowserBinding::SHEETS), false)?->getExpiresTime())->toBeLessThan(now()->getTimestamp());
    $this->get($callback)->assertRedirect('https://app.trik.test/settings/stores?sheets_error=expired');

    inboxAs($this->owner['headers'])->getJson('/v1/commerce/stores')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.account', 'sheets@example.com')
        ->assertJsonPath('data.0.scopes', ['openid', 'email', 'https://www.googleapis.com/auth/spreadsheets']);
});

it("keeps Google's access token encrypted in the cache, reads the approving account, and caps Google's answers (#564 review)", function (): void {
    config(['commerce.sheets.client_id' => 'cid', 'commerce.sheets.client_secret' => 'shh']);
    $claims = rtrim(strtr(base64_encode((string) json_encode(['email' => 'Laila@Example.com', 'sub' => '1'])), '+/', '-_'), '=');
    $this->sheetAnswer = fn () => Http::response(['properties' => ['title' => 'Laila orders'], 'sheets' => [['properties' => ['title' => 'Orders']]]]);
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.secret-access', 'expires_in' => 3599, 'refresh_token' => 'r1', 'id_token' => "e30.{$claims}.sig"]),
        'sheets.googleapis.com/*' => fn () => ($this->sheetAnswer)(),
    ]);
    $client = app(GoogleSheetsClient::class);
    expect($client->exchangeCode('code', 'https://api.trik.test/webhooks/google/oauth/callback'))->toBe(['refresh_token' => 'r1', 'account' => 'laila@example.com'])
        ->and(GoogleSheetsClient::accountOf('not-a-jwt'))->toBeNull();

    $store = inWs($this->ws, fn () => Store::query()->create([
        'platform' => 'sheets', 'shop_domain' => 'sheet:x', 'name' => 'Google Sheets', 'access_token' => 'refresh-1', 'scopes' => 'spreadsheets',
        'status' => 'active', 'installed_at' => now(), 'backfill' => ['status' => 'none'],
    ]));
    expect(inWs($this->ws, fn () => $client->spreadsheet($store, SHEET_ID))['title'])->toBe('Laila orders');
    $cached = (string) Cache::get('commerce:google-token:'.$store->id);
    expect($cached)->not->toBe('')->not->toContain('ya29')
        ->and(Crypt::decryptString($cached))->toBe('ya29.secret-access');
    inWs($this->ws, fn () => $client->spreadsheet($store, SHEET_ID));
    Http::assertSentCount(4); // the code exchange, the access token once, then two reads with the cached token

    config(['commerce.sheets.max_response_bytes' => 1024]);
    $this->sheetAnswer = fn () => Http::response(['properties' => ['title' => str_repeat('x', 4096)]]);
    expect(fn () => inWs($this->ws, fn () => $client->spreadsheet($store, SHEET_ID)))
        ->toThrow(fn (StoreCallFailed $e) => expect($e->reason)->toBe('response-too-large'));
});

it('shows what was agreed later in the rows it wrote, and never over a cell a person edited', function (): void {
    $store = sheetsConnected($this->owner);
    inboxAs($this->owner['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", ['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'language' => 'en',
        'columns' => ['order_number' => 'A', 'status' => 'B', 'items' => 'C', 'total' => 'D', 'payment' => 'E', 'address' => 'F']])->assertOk();
    $this->travel(2)->seconds();
    $a = sheetOrder($this->ws, '#3001');
    $b = sheetOrder($this->ws, '#3002');
    syncSheet($store);
    $rows = fn (): array => array_slice(FakeSheetsClient::sheets(SHEET_ID)['Orders'], 1);
    expect($rows()[0])->toBe(['#3001', 'New', '2 × Linen dress', '950.00 EGP', 'Cash on delivery', '12 شارع التحرير']);

    expect(inWs($this->ws, fn () => (string) DB::table('commerce_sheet_rows')->where('order_id', $a->id)->value('written_cells')))->not->toContain('التحرير')->not->toContain('u06'); // no copy of the address

    $sheets = FakeSheetsClient::sheets(SHEET_ID);
    $sheets['Orders'][2][2] = '2 x dress, gift wrap'; // the team's own words on the second row
    FakeSheetsClient::seed(SHEET_ID, 'Laila orders', $sheets);
    foreach ([$a, $b] as $o) {
        inWs($this->ws, fn () => app(ManageOrder::class)->depositPaid($o->id, 20000, null));
        inWs($this->ws, fn () => app(ManageOrder::class)->editItems($o->id, [new OrderItemInput('Linen dress', 1, 47500)], null, null, null));
    }
    syncSheet($store);
    expect(array_slice($rows()[0], 2, 3))->toBe(['1 × Linen dress', '475.00 EGP', 'Collect 275.00 EGP (paid 200.00 EGP)'])
        ->and(array_slice($rows()[1], 2, 3))->toBe(['2 x dress, gift wrap', '475.00 EGP', 'Collect 275.00 EGP (paid 200.00 EGP)']);
    $told = fn (Order $o, string $type): int => inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $o->id)->where('type', $type)->whereRaw("data->>'store' = 'sheets'")->count());
    expect([$told($a, 'store_updated'), $told($a, 'store_update_failed'), $told($b, 'store_update_failed')])->toBe([1, 0, 1]);

    syncSheet($store); // said once
    expect([$told($a, 'store_updated'), $told($b, 'store_update_failed')])->toBe([1, 1]);
});

it('starts from what the sheet says for rows written before it kept those cells', function (): void {
    $store = sheetsConnected($this->owner);
    inboxAs($this->owner['headers'])->putJson("/v1/commerce/stores/{$store->id}/sheet", ['spreadsheet' => SHEET_ID, 'sheet' => 'Orders', 'language' => 'en', 'columns' => ['order_number' => 'A', 'status' => 'B', 'total' => 'C']])->assertOk();
    $this->travel(2)->seconds();
    $order = sheetOrder($this->ws, '#3003');
    syncSheet($store);
    inWs($this->ws, fn () => DB::table('commerce_sheet_rows')->update(['written_cells' => null])); // as v1.12.0 left it
    syncSheet($store);
    inWs($this->ws, fn () => app(ManageOrder::class)->editItems($order->id, [new OrderItemInput('Linen dress', 1, 47500)], null, null, null));
    syncSheet($store);
    expect(FakeSheetsClient::sheets(SHEET_ID)['Orders'][1][2])->toBe('475.00 EGP');
});
