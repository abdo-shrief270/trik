<?php

declare(strict_types=1);

/*
 * Yes/no filters in a query string. The contract types them as booleans, so the web app and HQ send `true` and `false`,
 * which Laravel's `boolean` rule refuses with a 422 (App\Support\Http\QueryFlag accepts them).
 */
beforeEach(function (): void {
    config(['trik.features.commerce' => 'all']);
});

it('takes true and false on a seller\'s yes/no filters', function (string $path): void {
    $owner = ownerWithWorkspace();
    foreach (['true', 'false', '1', '0'] as $value) {
        inboxAs($owner['headers'])->getJson("/v1/{$path}={$value}")->assertOk();
    }
    inboxAs($owner['headers'])->getJson("/v1/{$path}=maybe")->assertUnprocessable();
})->with([
    'chat-links?active', 'developer/keys?include_revoked', 'catalog/products?in_stock', 'selling/discounts?archived',
    'orders?needs_address_fix', 'orders/counts?needs_address_fix', 'contacts?blocked', 'inbox/mentions?unread',
    'inbox/conversations?unread', 'inbox/conversations?mentioned', 'inbox/conversations?blocked', 'inbox/conversations?overdue',
]);
