<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use Carbon\CarbonImmutable;

/**
 * What a step did. `status`: done, skipped (with a `code`: why), failed (with a `code`), waiting (a wait step, until
 * `waitUntil`). `deferUntil`: nothing was done and nothing is recorded; the run sleeps and tries the same step again
 * then (marketing in quiet hours). `next`: false = the step's usual next, null = end, a step id = that step (branches).
 * `exit`: the run ends as exited with this reason (stop, handoff).
 */
final readonly class StepOutcome
{
    /** @param array<string, mixed> $outcome */
    public function __construct(
        public string $status,
        public ?string $code = null,
        public array $outcome = [],
        public ?int $costMicros = null,
        public ?string $messageId = null,
        public string|false|null $next = false,
        public ?CarbonImmutable $waitUntil = null,
        public ?CarbonImmutable $deferUntil = null,
        public ?string $exit = null,
    ) {}

    /** @param array<string, mixed> $outcome */
    public static function done(array $outcome = [], string|false|null $next = false): self
    {
        return new self('done', outcome: $outcome, next: $next);
    }

    /** @param array<string, mixed> $outcome */
    public static function skipped(string $code, array $outcome = []): self
    {
        return new self('skipped', $code, $outcome);
    }

    /** @param array<string, mixed> $outcome */
    public static function failed(string $code, array $outcome = []): self
    {
        return new self('failed', $code, $outcome);
    }

    public static function defer(CarbonImmutable $until, string $code): self
    {
        return new self('deferred', $code, deferUntil: $until);
    }
}
