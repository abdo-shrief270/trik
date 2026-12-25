<?php

declare(strict_types=1);

use App\Support\Queue\InOrder;
use App\Support\Queue\TakeTurn;
use App\Support\Queue\WaitsItsTurn;
use Modules\Ai\Application\Jobs\RespondToCustomer;

/*
 * A job with a place in a line (InOrder) keeps it only with both halves: the trait, which gives it the queue's job, and
 * TakeTurn before every other middleware. Without them it would run out of order and nobody would notice.
 */
it('gives every job that keeps an order the middleware that keeps it', function (): void {
    $jobs = [];
    foreach (glob(dirname(__DIR__, 2).'/modules/*/src/Application/Jobs/*.php') ?: [] as $file) {
        if (preg_match('#/modules/(\w+)/src/Application/Jobs/(\w+)\.php$#', $file, $m) === 1 && is_subclass_of($class = "Modules\\{$m[1]}\\Application\\Jobs\\{$m[2]}", InOrder::class)) {
            $jobs[] = $class;
        }
    }
    expect(count($jobs))->toBeGreaterThan(12);
    foreach ($jobs as $class) {
        $job = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        if ($class === RespondToCustomer::class) {
            continue; // its middleware names the conversation: checked below
        }
        expect(class_uses_recursive($class))->toContain(WaitsItsTurn::class)
            ->and($job->middleware()[0])->toBeInstanceOf(TakeTurn::class, $class);
    }
    expect((string) file_get_contents(dirname(__DIR__, 2).'/modules/Ai/src/Application/Jobs/RespondToCustomer.php'))->toContain('return [new TakeTurn, ')->toContain('use WaitsItsTurn;');
});
