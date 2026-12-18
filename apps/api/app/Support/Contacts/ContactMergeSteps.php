<?php

declare(strict_types=1);

namespace App\Support\Contacts;

/**
 * The modules that take part in a customer merge (#273), by key (the key names their part of the merge's record). Holds
 * class names, resolved per call with app(), so no request-scoped state is captured (Octane).
 */
final class ContactMergeSteps
{
    /** @var array<string, class-string<ContactMergeStep>> */
    private array $steps = [];

    /** @param class-string<ContactMergeStep> $step */
    public function register(string $key, string $step): void
    {
        $this->steps[$key] = $step;
    }

    /** @return array<string, ContactMergeStep> */
    public function all(): array
    {
        return array_map(fn (string $class): ContactMergeStep => app($class), $this->steps);
    }
}
