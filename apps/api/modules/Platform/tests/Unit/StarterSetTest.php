<?php

declare(strict_types=1);

use App\Support\Features\Dependencies;
use Modules\Platform\Domain\StarterSet;

/* The features a new shop starts with: the owner's list, and what the one button relies on. */

it('is the 13 features the owner approved for a shop on EasyOrders, and one more or less for the other shops', function (): void {
    $thirteen = ['commerce', 'own_meta_app', 'confirmation_ladder', 'order_checks', 'risk', 'risk_actions', 'deposits', 'call_queue',
        'interactive_messages', 'chat_commerce', 'notifications', 'campaigns', 'reports'];

    expect(StarterSet::of('easyorders'))->toBe($thirteen)
        ->and(array_values(array_diff(StarterSet::of('woocommerce'), $thirteen)))->toBe(['commerce_woocommerce'])
        ->and(array_values(array_diff(StarterSet::of('custom'), $thirteen)))->toBe(['commerce_custom'])
        ->and(StarterSet::of('none'))->toBe(array_values(array_diff($thirteen, ['commerce'])));
});

it('has everything each feature needs, before it', function (string $store): void {
    $seen = [];
    foreach (StarterSet::of($store) as $feature) {
        expect(array_diff(Dependencies::needs($feature), $seen))->toBe([]);
        $seen[] = $feature;
    }
})->with(StarterSet::STORES);

it('has its line in Trik HQ for every feature and group, in both languages', function (string $locale): void {
    /** @var array{start: array{what: array<string, string>, groups: array<string, string>}} $words */
    $words = json_decode((string) file_get_contents(dirname(__DIR__, 5)."/admin/i18n/locales/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR);

    expect(array_diff(array_keys(StarterSet::all()), array_keys($words['start']['what'])))->toBe([])
        ->and(array_diff(array_keys(StarterSet::GROUPS), array_keys($words['start']['groups'])))->toBe([]);
})->with(['ar', 'en']);
