<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Modules\Automations\Infrastructure\Models\Automation;
use Modules\Automations\Infrastructure\Models\Run;
use Modules\Contacts\Application\ContactDirectory;

/**
 * Automation runs in privacy requests (#293): which automations ran for the person, when and how they ended. A direct
 * erasure (`erase`) deletes the runs and their steps (what started each one, the step results); a store's request
 * leaves them.
 */
final class AutomationsPersonalData implements PersonalDataSource
{
    public function __construct(private readonly ContactDirectory $contacts) {}

    public function name(): string
    {
        return 'automation_runs';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        $contactIds = $subject->phones === [] ? [] : $this->contacts->idsForPhones($subject->phones);
        if ($contactIds === []) {
            return [];
        }
        $runs = Run::query()->whereIn('contact_id', $contactIds)->orderBy('created_at')->limit(5000)->get();
        $names = Automation::query()->whereIn('id', $runs->pluck('automation_id')->unique())->pluck('name', 'id');

        return array_values($runs->map(fn (Run $r): array => [
            'automation' => $names[$r->automation_id] ?? null,
            'trigger' => $r->trigger_type,
            'status' => $r->status->value,
            'exit_reason' => $r->exit_reason,
            'started_at' => $r->created_at?->toIso8601String(),
            'finished_at' => $r->finished_at?->toIso8601String(),
        ])->all());
    }

    public function redact(DataSubject $subject): int
    {
        if (! $subject->erase || $subject->phones === []) {
            return 0;
        }
        $contactIds = $this->contacts->idsForPhones($subject->phones);

        return $contactIds === [] ? 0 : (int) Run::query()->whereIn('contact_id', $contactIds)->delete();
    }
}
