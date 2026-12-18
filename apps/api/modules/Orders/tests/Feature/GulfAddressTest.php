<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Gulf regions on order addresses (#296). */
function gulfOrder(string $phone, string $raw, string $externalId = 'G-1', ?Address $address = null): OrderInput
{
    return new OrderInput(
        source: OrderSource::Shopify, externalId: $externalId, number: '#'.$externalId, customerPhone: $phone, customerName: 'Sara',
        address: $address ?? new Address(raw: $raw), items: [new OrderItemInput('عباية', 1, 30000)], placedAt: now()->subHour(),
    );
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Sara Store');
    $this->ws = $this->owner['workspace'];
    $this->ctx = app(TenantContext::class);
});

it('reads a Gulf customer\'s address with their country\'s regions, picked by the phone', function (): void {
    $order = $this->ctx->run($this->ws, fn (): Order => app(RecordOrder::class)->handle(gulfOrder('+96550012345', 'السالمية قطعة 5 شارع 10 منزل 12')));

    expect($order->address)->toMatchArray(['country' => 'KW', 'raw' => 'السالمية قطعة 5 شارع 10 منزل 12'])
        ->and($order->address_check['suggestion'])->toMatchArray(['country' => 'KW', 'region' => 'KW-HA', 'governorate' => 'KW-HA', 'area' => 'السالمية'])
        ->and($order->address_check['district']['code'] ?? null)->toBe('KW-HA.salmiya')
        ->and($order->address_check['governorate_source'])->toBe('district');

    // Riyadh, Olaya: Saudi data; the same text from an Egyptian number stays Egyptian (no Gulf country, no Gulf region)
    $sa = $this->ctx->run($this->ws, fn (): Order => app(RecordOrder::class)->handle(gulfOrder('+966512345678', 'الرياض حي العليا شارع التحلية', 'G-2')));
    expect($sa->address_check['suggestion'])->toMatchArray(['country' => 'SA', 'region' => 'SA-01'])
        ->and($sa->address_check['district']['code'] ?? null)->toBe('SA-01.olaya');
    $eg = $this->ctx->run($this->ws, fn (): Order => app(RecordOrder::class)->handle(gulfOrder('01012345678', '12 شارع التحرير الدقي الجيزة', 'G-3')));
    expect($eg->address)->not->toHaveKey('country')
        ->and($eg->address_check['suggestion'])->not->toHaveKey('country')
        ->and($eg->address_check['suggestion']['governorate'])->toBe('GZ');
});

it('keeps Egyptian addresses exactly as before when the gulf feature is off', function (): void {
    config(['trik.features.gulf' => 'none']);
    $order = $this->ctx->run($this->ws, fn (): Order => app(RecordOrder::class)->handle(gulfOrder('+96550012345', 'السالمية قطعة 5')));

    expect($order->address)->not->toHaveKey('country')
        ->and($order->address_check['suggestion'])->not->toHaveKey('region');
});

it('takes a Gulf region on the order address API, with its country, behind the flag', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $id = $this->ctx->run($this->ws, fn () => app(RecordOrder::class)->handle(gulfOrder('+97433123456', 'الدوحة'))->id);
    $h = $agent['headers'];

    $fixed = inboxAs($h)->patchJson("/v1/orders/{$id}", ['address' => ['region' => 'QA-DA', 'area' => 'الخليج الغربي', 'street' => 'شارع 820', 'building' => '15']])
        ->assertOk()->json('data.address');
    expect($fixed)->toMatchArray(['country' => 'QA', 'region' => 'QA-DA', 'governorate' => 'QA-DA', 'line' => '15 شارع 820، الخليج الغربي، الدوحة', 'needs_fix' => false]);

    // the older field name works too, and the country may be sent with it
    inboxAs($h)->patchJson("/v1/orders/{$id}", ['address' => ['governorate' => 'BH-13', 'country' => 'BH', 'area' => 'السيف', 'street' => 'طريق 2803']])
        ->assertOk()->assertJsonPath('data.address.region', 'BH-13')->assertJsonPath('data.address.country', 'BH');
    // forged: a region of another country, two regions that disagree, unknown codes
    foreach ([
        ['region' => 'SA-01', 'country' => 'AE'],
        ['region' => 'SA-01', 'governorate' => 'SA-02'],
        ['region' => 'SA-99'],
        ['region' => 'KW'],
        ['governorate' => 'C', 'country' => 'SA'],
        ['country' => 'JO'],
    ] as $forged) {
        inboxAs($h)->patchJson("/v1/orders/{$id}", ['address' => [...$forged, 'area' => 'a', 'street' => 'b']])->assertUnprocessable();
    }

    // the board filters by a Gulf region
    inboxAs($h)->getJson('/v1/orders/board?governorate=BH-13')->assertOk();
    inboxAs($h)->getJson('/v1/orders/board?governorate=ZZ-99')->assertUnprocessable();

    // the flag off: no Gulf region and no Gulf country; Egypt keeps working
    config(['trik.features.gulf' => 'none']);
    inboxAs($h)->patchJson("/v1/orders/{$id}", ['address' => ['region' => 'QA-DA', 'area' => 'a', 'street' => 'b']])->assertUnprocessable();
    inboxAs($h)->patchJson("/v1/orders/{$id}", ['address' => ['country' => 'QA', 'area' => 'a', 'street' => 'b']])->assertUnprocessable();
    inboxAs($h)->patchJson("/v1/orders/{$id}", ['address' => ['governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير']])->assertOk()
        ->assertJsonPath('data.address.governorate', 'GZ');
});

it('keeps another workspace\'s order out of reach with a Gulf address (IDOR)', function (): void {
    $other = ownerWithWorkspace('Other Store');
    $id = $this->ctx->run($this->ws, fn () => app(RecordOrder::class)->handle(gulfOrder('+96892123456', 'مسقط القرم'))->id);

    inboxAs($other['headers'])->patchJson("/v1/orders/{$id}", ['address' => ['region' => 'OM-MA', 'area' => 'القرم', 'street' => 'x']])->assertNotFound();
    $this->ctx->run($this->ws, fn () => expect(Order::query()->findOrFail($id)->address['region'] ?? null)->toBeNull());
});

it('reads stored addresses from before #296 as Egyptian, and Gulf ones with their region', function (): void {
    $old = Address::fromArray(['raw' => 'x', 'governorate' => 'C', 'area' => 'مدينة نصر']);
    expect($old->countryCode())->toBe('EG')->and($old->governorate?->value)->toBe('C')->and($old->toArray())->toBe([
        'raw' => 'x', 'governorate' => 'C', 'area' => 'مدينة نصر', 'street' => null, 'building' => null, 'floor' => null, 'apartment' => null, 'landmark' => null,
    ]);
    $gulf = Address::fromArray(['governorate' => 'AE-DU', 'area' => 'ديرة', 'street' => 'شارع المكتوم']);
    expect($gulf->countryCode())->toBe('AE')->and($gulf->governorate)->toBeNull()->and($gulf->regionCode())->toBe('AE-DU')
        ->and($gulf->isDeliverable())->toBeTrue()->and($gulf->line())->toBe('شارع المكتوم، ديرة، دبي')
        ->and($gulf->toArray())->toMatchArray(['country' => 'AE', 'region' => 'AE-DU', 'governorate' => 'AE-DU']);
    // Bahrain's governorates and Egypt's Beheira (BH) never mix
    expect(Address::fromArray(['governorate' => 'BH'])->countryCode())->toBe('EG')
        ->and(Address::fromArray(['governorate' => 'BH-15'])->countryCode())->toBe('BH');
});
