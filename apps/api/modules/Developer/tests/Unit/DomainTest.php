<?php

declare(strict_types=1);

use App\Support\Developer\ApiKeySecret;
use Modules\Developer\Domain\EventType;
use Modules\Developer\Domain\OneTimeCode;
use Modules\Developer\Domain\Scope;

it('expands wildcards and refuses unknown events', function (): void {
    expect(EventType::expand(['order.*']))->toContain('order.created', 'order.delivery_changed')->not->toContain('message.received')
        ->and(EventType::expand(['*']))->toHaveCount(count(EventType::ALL))
        ->and(EventType::expand(['message.received', 'message.received']))->toBe(['message.received'])
        ->and(EventType::scopeFor('order.created'))->toBe('orders:read')
        ->and(EventType::scopeFor('automation.run_failed'))->toBe('webhooks:read');
});

it('maps every scope to a permission and normalises lists', function (): void {
    foreach (Scope::names() as $scope) {
        expect(Scope::permissionFor($scope))->toBeString()->toContain('.');
    }
    expect(Scope::normalise(['orders:read', 'contacts:read', 'orders:read']))->toBe(['contacts:read', 'orders:read']);
});

it('makes keys of the right shape and compares them in constant time', function (): void {
    [$prefix, $key] = ApiKeySecret::generate('trk_dev');
    expect($key)->toStartWith($prefix.'_')->and(ApiKeySecret::wellFormed($key, 'trk_dev'))->toBeTrue()
        ->and(ApiKeySecret::wellFormed($key, 'trk_live'))->toBeFalse()
        ->and(ApiKeySecret::matches(ApiKeySecret::hash($key), $key))->toBeTrue()
        ->and(ApiKeySecret::matches(ApiKeySecret::hash($key), $key.'x'))->toBeFalse();
});

it('makes six-digit codes and keys their hash to the code row', function (): void {
    $code = OneTimeCode::generate(6);
    expect($code)->toMatch('/^\d{6}$/')
        ->and(OneTimeCode::hash('pepper', 'a', $code))->not->toBe(OneTimeCode::hash('pepper', 'b', $code))
        ->and(OneTimeCode::hash('pepper', 'a', $code))->toHaveLength(64);
});
