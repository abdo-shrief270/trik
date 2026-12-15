<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use Illuminate\Support\Carbon;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Orders\Application\CustomerValue;
use Modules\Orders\Application\CustomerValues;
use Modules\Risk\Application\CustomerRisk;

/**
 * Whether customers are blocked (#72) and their risk flags (#79): the team's manual flag, then the ones Risk derives
 * from their orders. For lists (the inbox): two queries whatever the number of contacts.
 */
final class ContactFlags
{
    public function __construct(private readonly CustomerValues $values, private readonly CustomerRisk $risk) {}

    /**
     * @param  list<string>  $contactIds
     * @return array<string, array{blocked: bool, flags: list<array<string, mixed>>}>
     */
    public function forContacts(array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }
        $rows = Contact::query()->whereIn('id', array_values(array_unique($contactIds)))->toBase()
            ->get(['id', 'blocked_at', 'flagged_at', 'flagged_by', 'flag_reason']);
        $values = $this->values->forContacts(array_values(array_map(fn (object $r): string => (string) $r->id, $rows->all())));
        $derived = $this->risk->flags($values);

        $out = [];
        foreach ($rows as $row) {
            $id = (string) $row->id;
            $out[$id] = [
                'blocked' => $row->blocked_at !== null,
                'flags' => [...self::manual($row->flagged_at, $row->flagged_by, $row->flag_reason), ...($derived[$id] ?? [])],
            ];
        }

        return $out;
    }

    /**
     * The flags of rows already read (the contacts list: `id`, `flagged_at`, `flagged_by`, `flag_reason`) with their
     * values already read: no query.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, CustomerValue>  $values
     * @return array<string, list<array<string, mixed>>>
     */
    public function forRows(array $rows, array $values): array
    {
        $derived = $this->risk->flags($values);
        $out = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $out[$id] = [...self::manual($row['flagged_at'] ?? null, $row['flagged_by'] ?? null, $row['flag_reason'] ?? null), ...($derived[$id] ?? [])];
        }

        return $out;
    }

    /**
     * One contact's flags, from a value already read (the profile).
     *
     * @return list<array<string, mixed>>
     */
    public function of(Contact $contact, CustomerValue $value): array
    {
        return [...self::manual($contact->flagged_at, $contact->flagged_by, $contact->flag_reason), ...($this->risk->flags([$contact->id => $value])[$contact->id] ?? [])];
    }

    /** @return list<array<string, mixed>> */
    private static function manual(mixed $at, mixed $by, mixed $reason): array
    {
        if ($at === null) {
            return [];
        }

        return [[
            'code' => 'manual',
            'source' => 'manual',
            'reason' => is_string($reason) ? $reason : null,
            'data' => null,
            'at' => Carbon::parse($at instanceof \DateTimeInterface ? $at->format(DATE_ATOM) : (string) $at)->utc()->toIso8601String(),
            'by' => is_string($by) ? $by : null,
        ]];
    }
}
