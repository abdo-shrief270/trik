<?php

declare(strict_types=1);

use App\Support\Tenancy\CarriesWorkspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Str;

final class RecordWorkspaceJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** @var list<string|null> */
    public static array $seen = [];

    public function handle(TenantContext $context): void
    {
        self::$seen[] = $context->id();
    }
}

final class OwnWorkspaceJob implements CarriesWorkspace, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(private readonly string $workspace) {}

    public function workspaceId(): string
    {
        return $this->workspace;
    }

    public function handle(TenantContext $context): void
    {
        RecordWorkspaceJob::$seen[] = $context->id();
    }
}

beforeEach(fn () => RecordWorkspaceJob::$seen = []);

it('carries the workspace into queued jobs and restores it on the worker', function (): void {
    config(['queue.default' => 'database']);
    $ctx = app(TenantContext::class);
    $id = (string) Str::uuid();

    // braces matter: a PendingDispatch is pushed when it is destroyed
    $ctx->run($id, function (): void {
        RecordWorkspaceJob::dispatch();
    });
    expect($ctx->id())->toBeNull();

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

    expect(RecordWorkspaceJob::$seen)->toBe([$id])
        ->and($ctx->id())->toBeNull(); // cleared after the job
});

it('does not clear the caller context when a job runs synchronously', function (): void {
    config(['queue.default' => 'sync']);
    $ctx = app(TenantContext::class);
    $id = (string) Str::uuid();

    $ctx->run($id, function () use ($ctx, $id): void {
        RecordWorkspaceJob::dispatch();
        expect($ctx->id())->toBe($id);
    });

    expect(RecordWorkspaceJob::$seen)->toBe([$id]);
});

it('runs jobs without a workspace when none was active', function (): void {
    config(['queue.default' => 'sync']);
    RecordWorkspaceJob::dispatch();

    expect(RecordWorkspaceJob::$seen)->toBe([null]);
});

it('runs a job that says its own workspace there, wherever it was queued', function (): void {
    config(['queue.default' => 'database']);
    $ctx = app(TenantContext::class);
    [$own, $other] = [(string) Str::uuid(), (string) Str::uuid()];

    dispatch(new OwnWorkspaceJob($own)); // nobody's workspace is open
    $ctx->run($other, function () use ($own): void {
        dispatch(new OwnWorkspaceJob($own));
    });
    foreach (range(1, 2) as $_) {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);
    }

    expect(RecordWorkspaceJob::$seen)->toBe([$own, $own])->and($ctx->id())->toBeNull();
});
