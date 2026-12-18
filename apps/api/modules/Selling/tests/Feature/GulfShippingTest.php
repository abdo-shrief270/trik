<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/* Shipping rates and quotes for Gulf regions and places (#296, `gulf`). */
beforeEach(function (): void {
    config(['trik.features.chat_commerce' => 'all']);
    app()->instance(Realtime::class, new RecordingRealtime);
    $s = inboxWithConversation('Gulf Store');
    $this->headers = $s['headers'];
});

function gulfRate(array $headers, array $body): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'r-'.Str::random(12)])->postJson('/v1/selling/shipping-rates', $body);
}

it('quotes a Gulf region and its places, and refuses places of another region', function (): void {
    gulfRate($this->headers, ['governorate' => 'SA-01', 'base_fee' => 2500])->assertCreated()->assertJsonPath('data.governorate', 'SA-01');
    gulfRate($this->headers, ['governorate' => 'SA-01', 'district' => 'SA-01.olaya', 'base_fee' => 1500, 'min_days' => 0, 'max_days' => 1])->assertCreated();
    gulfRate($this->headers, ['governorate' => 'KW-HA', 'base_fee' => 1250])->assertCreated();
    gulfRate($this->headers, ['governorate' => 'SA-02', 'district' => 'SA-01.olaya', 'base_fee' => 1])->assertStatus(422);
    gulfRate($this->headers, ['governorate' => 'GZ', 'district' => 'SA-01.olaya', 'base_fee' => 1])->assertStatus(422);
    gulfRate($this->headers, ['governorate' => 'SA-99', 'base_fee' => 1])->assertStatus(422);

    $q = fn (array $b): TestResponse => inboxAs($this->headers)->postJson('/v1/selling/shipping/quote', $b);
    $q(['governorate' => 'SA-01', 'area' => 'العليا'])->assertOk()->assertJsonPath('data.fee', 1500)->assertJsonPath('data.district', 'SA-01.olaya');
    $q(['governorate' => 'SA-01', 'area' => 'Al Olaya'])->assertOk()->assertJsonPath('data.fee', 1500);
    $q(['governorate' => 'SA-01', 'area' => 'SA-01.olaya'])->assertOk()->assertJsonPath('data.fee', 1500);
    $q(['governorate' => 'SA-01', 'area' => 'الخرج'])->assertOk()->assertJsonPath('data.fee', 2500)->assertJsonPath('data.district', 'SA-01.kharj');
    $q(['governorate' => 'KW-HA', 'area' => 'السالمية'])->assertOk()->assertJsonPath('data.fee', 1250)->assertJsonPath('data.district', 'KW-HA.salmiya');
    $q(['governorate' => 'AE-DU'])->assertStatus(422)->assertJsonPath('code', 'shipping-not-covered');

    // the flag off: Gulf codes are refused, Egypt is unchanged
    config(['trik.features.gulf' => 'none']);
    $q(['governorate' => 'SA-01'])->assertStatus(422);
    gulfRate($this->headers, ['governorate' => 'AE-DU', 'base_fee' => 1])->assertStatus(422);
    gulfRate($this->headers, ['governorate' => 'GZ', 'base_fee' => 4000])->assertCreated();
    $q(['governorate' => 'GZ'])->assertOk()->assertJsonPath('data.fee', 4000);
});
