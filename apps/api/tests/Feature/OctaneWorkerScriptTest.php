<?php

declare(strict_types=1);

use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Octane;
use Laravel\Octane\Worker;
use Modules\WhatsApp\Application\MetaIntake;

/*
 * bin/frankenphp-worker.php is Octane's worker with a short way in for Meta's deliveries. Octane's own may change with an update: then
 * this fails, and the change belongs into ours (compare the two, then write the new hash here).
 */
it('is made from the worker of the installed Octane', function (): void {
    expect(hash_file('sha256', base_path('vendor/laravel/octane/bin/frankenphp-worker.php')))->toBe('c07e07780632132ca1be8de894d0071c0b59ddacf8e39ef459f60cd9d626f789');
});

it('finds in Octane what the short way uses beside it', function (): void {
    expect(method_exists(Worker::class, 'application'))->toBeTrue()
        ->and(array_map(fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(RequestReceived::class, '__construct'))->getParameters()))->toBe(['app', 'sandbox', 'request'])
        ->and(Octane::prepareApplicationForNextOperation())->not->toBeEmpty()->each->toBeString();
});

it('is what the image runs, and asks the intake at the address Meta calls', function (): void {
    expect(file_get_contents(base_path('Dockerfile')))->toContain('cp bin/frankenphp-worker.php public/frankenphp-worker.php')
        ->and(file_get_contents(base_path('bin/frankenphp-worker.php')))->toContain('MetaIntake::PATH')
        ->and(route('whatsapp.webhooks.meta', absolute: false))->toBe(MetaIntake::PATH);
});
