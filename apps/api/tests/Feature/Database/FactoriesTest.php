<?php

declare(strict_types=1);

use Modules\Addresses\Domain\Governorate;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Platform\Application\Demo\EgyptianFake;

/* Factories with made-up Egyptian data (#93): inside a workspace, valid rows, realistic numbers and addresses. */

it('makes Egyptian customers, orders and conversations in the active workspace', function (): void {
    $owner = ownerWithWorkspace();
    $other = ownerWithWorkspace('Other')['workspace'];

    [$orders, $conversations] = inWs($owner['workspace'], fn (): array => [
        Order::factory()->count(5)->create(),
        Conversation::factory()->count(2)->create(),
    ]);
    inWs($owner['workspace'], fn () => Order::factory()->confirmed()->create());

    foreach ($orders as $order) {
        expect($order->workspace_id)->toBe($owner['workspace'])
            ->and($order->customer_phone)->toMatch('/^201[0125]\d{8}$/')
            ->and($order->total)->toBe($order->subtotal + $order->shipping)
            ->and($order->cod_amount)->toBe($order->total)
            ->and(Governorate::tryFrom($order->address['governorate']))->not->toBeNull()
            ->and($order->customer_name)->toMatch('/\p{Arabic}/u');
    }
    inWs($owner['workspace'], function () use ($orders, $conversations): void {
        expect(Contact::query()->whereKey($orders[0]->contact_id)->value('phone'))->toBe($orders[0]->customer_phone)
            ->and(Order::query()->where('status', 'confirmed')->count())->toBe(1)
            ->and(Conversation::query()->whereKey($conversations[0]->id)->first()?->status->value)->toBe('open');
    });
    // and nothing of it is visible from another workspace
    expect(inWs($other, fn () => Order::query()->count() + Contact::query()->count()))->toBe(0);
});

it('makes numbers in the stored and the typed form, and English names on request', function (): void {
    foreach (range(1, 50) as $_) {
        expect(EgyptianFake::mobile())->toMatch('/^201[0125]\d{8}$/')
            ->and(EgyptianFake::localMobile())->toMatch('/^01[0125]\d{8}$/');
    }
    expect(EgyptianFake::name('en'))->toMatch('/^[A-Za-z-]+ [A-Za-z-]+$/')
        ->and(EgyptianFake::address('en')['raw'])->toContain('floor');
});

it('answers to trik:seed-demo, and refuses it in production', function (): void {
    config(['app.env' => 'production']);

    $this->artisan('trik:seed-demo')->assertFailed()->expectsOutputToContain('production');
});
