<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Exceptions\UnsupportedCapability;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\MediaMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Tests\Fixtures\ProviderFixture;

/*
 * The WhatsApp provider contract. Every adapter must pass every test here;
 * add the new provider to the dataset when you add an adapter.
 */
dataset('providers', ['360dialog', 'meta_cloud', 'fake']);

beforeEach(fn () => Http::preventStrayRequests());

it('sends every message type and returns the provider message id', function (string $provider): void {
    $adapter = ProviderFixture::for($provider)->adapter();
    $to = PhoneNumber::fromString('01012345678');

    foreach ([
        new TextMessage('أهلاً يا منى'),
        new TemplateMessage('order_confirm', 'ar', [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'منى']]]]),
        new ButtonsMessage('أكد الأوردر؟', ['confirm' => 'تأكيد', 'cancel' => 'إلغاء']),
        new MediaMessage('image', link: 'https://example.com/p.jpg', caption: 'المنتج'),
    ] as $message) {
        expect($adapter->send($to, $message)->messageId)->toStartWith('wamid.');
    }
})->with('providers');

it('lists templates in one shape', function (string $provider): void {
    $templates = ProviderFixture::for($provider)->adapter()->templates();

    expect($templates)->toHaveCount(1)
        ->and($templates[0]->name)->toBe('order_confirm')
        ->and($templates[0]->language)->toBe('ar')
        ->and($templates[0]->status)->toBe('approved')
        ->and($templates[0]->category)->toBe('utility')
        ->and($templates[0]->components)->not->toBeEmpty();
})->with('providers');

it('reads every page of a Meta WABA\'s templates (250 a page), so the send check knows them all', function (): void {
    $pages = [];
    Http::fake(['graph.facebook.com/v24.0/WABA-1/message_templates*' => function ($request) use (&$pages) {
        $after = $request->data()['after'] ?? null;
        $pages[] = $after;
        $page = $after === null ? 0 : (int) $after;
        $rows = array_map(fn (int $i): array => [...ProviderFixture::TEMPLATE, 'name' => "t_{$page}_{$i}", 'id' => "{$page}-{$i}"], range(1, $page < 2 ? 250 : 3));

        return Http::response(['data' => $rows, 'paging' => array_filter([
            'cursors' => ['before' => 'b', 'after' => (string) ($page + 1)],
            'next' => $page < 2 ? 'https://graph.facebook.com/v24.0/WABA-1/message_templates?after='.($page + 1) : null,
        ])]);
    }]);

    $templates = ProviderFixture::for('meta_cloud')->adapter()->templates();

    expect($templates)->toHaveCount(503)
        ->and($pages)->toBe([null, '1', '2'])
        ->and(end($templates)->name)->toBe('t_2_3');
});

it('reads every page of a 360dialog channel\'s templates (limit and offset, until `total`)', function (): void {
    $offsets = [];
    Http::fake(['waba-v2.360dialog.io/v1/configs/templates*' => function ($request) use (&$offsets) {
        $offset = (int) ($request->data()['offset'] ?? 0);
        $offsets[] = $offset;
        expect((int) $request->data()['limit'])->toBe(1000);
        $rows = array_map(fn (int $i): array => [...ProviderFixture::TEMPLATE, 'name' => 't_'.($offset + $i)], range(1, $offset < 2000 ? 1000 : 3));

        return Http::response(['count' => count($rows), 'filters' => [], 'limit' => 1000, 'offset' => $offset, 'sort' => ['id'], 'total' => 2003, 'waba_templates' => $rows]);
    }]);

    $templates = ProviderFixture::for('360dialog')->adapter()->templates();

    expect($templates)->toHaveCount(2003)
        ->and($offsets)->toBe([0, 1000, 2000])
        ->and(end($templates)->name)->toBe('t_2003');
});

it('keeps paging 360dialog templates until `total` even when a page is shorter than the limit asked for', function (): void {
    $offsets = [];
    Http::fake(['waba-v2.360dialog.io/v1/configs/templates*' => function ($request) use (&$offsets) {
        $offset = (int) ($request->data()['offset'] ?? 0);
        $offsets[] = $offset;
        $rows = array_map(fn (int $i): array => [...ProviderFixture::TEMPLATE, 'name' => 't_'.($offset + $i)], range(1, min(100, 250 - $offset))); // the provider caps a page at 100

        return Http::response(['count' => count($rows), 'offset' => $offset, 'total' => 250, 'waba_templates' => $rows]);
    }]);

    expect(ProviderFixture::for('360dialog')->adapter()->templates())->toHaveCount(250)
        ->and($offsets)->toBe([0, 100, 200]);
});

it('stops on a short page when 360dialog gives no `total`', function (): void {
    $offsets = [];
    Http::fake(['waba-v2.360dialog.io/v1/configs/templates*' => function ($request) use (&$offsets) {
        $offsets[] = (int) ($request->data()['offset'] ?? 0);

        return Http::response(['waba_templates' => [[...ProviderFixture::TEMPLATE, 'name' => 'only_one']]]);
    }]);

    expect(ProviderFixture::for('360dialog')->adapter()->templates())->toHaveCount(1)->and($offsets)->toBe([0]);
});

it('stops on an empty page even when `total` says there are more', function (): void {
    $calls = 0;
    Http::fake(['waba-v2.360dialog.io/v1/configs/templates*' => function () use (&$calls) {
        return Http::response(['total' => 5000, 'waba_templates' => ++$calls === 1 ? [ProviderFixture::TEMPLATE] : []]);
    }]);

    expect(ProviderFixture::for('360dialog')->adapter()->templates())->toHaveCount(1)->and($calls)->toBe(2);
});

it('stops paging at the cap (6,000 templates) even when the provider says there are more', function (): void {
    $calls = 0;
    Http::fake(['waba-v2.360dialog.io/v1/configs/templates*' => function ($request) use (&$calls) {
        $calls++;
        $offset = (int) ($request->data()['offset'] ?? 0);

        return Http::response(['count' => 1000, 'offset' => $offset, 'total' => 50_000, 'waba_templates' => array_map(fn (int $i): array => [...ProviderFixture::TEMPLATE, 'name' => 't_'.($offset + $i)], range(1, 1000))]);
    }]);

    expect(ProviderFixture::for('360dialog')->adapter()->templates())->toHaveCount(6000)
        ->and($calls)->toBe(6);
});

it('stops paging templates at the deadline: no page starts after it, and the failure is retryable', function (string $provider): void {
    $pages = 0;
    $page = function () use (&$pages, $provider) {
        $pages++;
        $this->travel(4)->seconds(); // a slow provider
        $row = [...ProviderFixture::TEMPLATE, 'name' => "t_{$pages}"];

        return $provider === '360dialog'
            ? Http::response(['count' => 1000, 'offset' => ($pages - 1) * 1000, 'total' => 6000, 'waba_templates' => array_fill(0, 1000, $row)])
            : Http::response(['data' => array_fill(0, 250, $row), 'paging' => ['cursors' => ['after' => "c{$pages}"], 'next' => "https://graph.facebook.com/next/{$pages}"]]);
    };
    Http::fake(['waba-v2.360dialog.io/v1/configs/templates*' => $page, 'graph.facebook.com/v24.0/WABA-1/message_templates*' => $page]);
    $adapter = ProviderFixture::for($provider)->adapter();

    // pages start at 0, 4 and 8 seconds; the 4th would start at 12, past the 10 s deadline
    expect(fn () => $adapter->templates(now()->addSeconds(10)))->toThrow(fn (ProviderRequestFailed $e) => expect($e->retryable)->toBeTrue());
    expect($pages)->toBe(3);
})->with(['360dialog', 'meta_cloud']);

it('creates and deletes templates', function (string $provider): void {
    $adapter = ProviderFixture::for($provider)->adapter();

    expect($adapter->createTemplate('new_one', 'ar', 'UTILITY', [['type' => 'BODY', 'text' => 'مرحبا']]))->not->toBe('');
    $adapter->deleteTemplate('order_confirm');
})->with('providers');

it('downloads media', function (string $provider): void {
    $file = ProviderFixture::for($provider)->adapter()->downloadMedia('media-1');

    expect($file->mimeType)->toBe('image/jpeg')->and($file->contents)->not->toBe('');
})->with('providers');

it('marks messages as read', function (string $provider): void {
    ProviderFixture::for($provider)->adapter()->markRead('wamid.IN1');
})->with('providers')->throwsNoExceptions();

it('keeps capabilities honest: unsupported features throw, supported ones work', function (string $provider): void {
    $adapter = ProviderFixture::for($provider)->adapter();

    $calls = [
        Capability::NumberInfo->value => fn () => $adapter->numberInfo(),
        Capability::ConfigureWebhook->value => fn () => $adapter->configureWebhook('https://api.trik.chat/webhooks/x', 'secret'),
        Capability::TemplateEdits->value => fn () => $adapter->editTemplate($provider === 'fake' ? 'fake-order_update' : '1234567', 'utility', [['type' => 'BODY', 'text' => 'Your order {{1}} is ready.']]),
    ];
    if ($provider === 'fake') {
        $adapter->createTemplate('order_update', 'ar', 'utility', [['type' => 'BODY', 'text' => 'x']]);
    }

    foreach ($calls as $capability => $call) {
        $supported = $adapter->supports(Capability::from($capability));

        if ($supported) {
            $call();
        } else {
            expect($call)->toThrow(UnsupportedCapability::class);
        }

        expect(in_array(Capability::from($capability), $adapter->capabilities(), true))->toBe($supported);
    }
})->with('providers');

it('reports throttling as retryable', function (string $provider): void {
    $fixture = ProviderFixture::for($provider);
    $fixture->failNextSend(429, '130429');
    $adapter = $fixture->adapter();

    try {
        $adapter->send(PhoneNumber::fromString('01012345678'), new TextMessage('hi'));
        $this->fail('expected a failure');
    } catch (ProviderRequestFailed $e) {
        expect($e->retryable)->toBeTrue()->and($e->providerCode)->toBe('130429');
    }
})->with('providers');

it('reports permanent errors as not retryable', function (string $provider): void {
    $fixture = ProviderFixture::for($provider);
    $fixture->failNextSend(400, '131026');
    $adapter = $fixture->adapter();

    try {
        $adapter->send(PhoneNumber::fromString('01012345678'), new TextMessage('hi'));
        $this->fail('expected a failure');
    } catch (ProviderRequestFailed $e) {
        expect($e->retryable)->toBeFalse()->and($e->httpStatus)->toBe(400);
    }
})->with('providers');
