<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Privacy\PersonalDataMask;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Infrastructure\Models\Consent;
use Modules\Contacts\Infrastructure\Models\Contact;

/**
 * The workspace's marketing consent at a glance (W33): per purpose, how many customers have granted, revoked, or never
 * answered (no record), and the latest changes with who they concern. One grouped query on
 * `contacts_consents_current_idx` (the newest record per contact and purpose), in the active workspace: named in the
 * query besides row-level security, or the index can't give its order and the whole ledger is sorted on disk (250,000
 * customers: 0.2 s instead of 0.5–0.8 s). Phones are masked for people without `contacts.pii.view`.
 */
final class ConsentSummary
{
    public function __construct(private readonly TenantContext $tenant) {}

    public const int RECENT = 20;

    /** @return array{total_contacts: int, purposes: list<array{purpose: string, granted: int, revoked: int, unknown: int}>} */
    public function counts(string $channel = 'whatsapp'): array
    {
        $total = Contact::query()->count();
        $counts = ['marketing' => ['granted' => 0, 'revoked' => 0], 'utility' => ['granted' => 0, 'revoked' => 0]];
        foreach (DB::select(
            'select purpose, status, count(*) as n from (select distinct on (purpose, contact_id) purpose, status from contacts_consents'
            .' where workspace_id = ? and channel = ? order by purpose, contact_id, id desc) latest group by purpose, status',
            [$this->tenant->require(), $channel],
        ) as $r) {
            if (isset($counts[(string) $r->purpose][(string) $r->status])) {
                $counts[(string) $r->purpose][(string) $r->status] = (int) $r->n;
            }
        }
        $purposes = [];
        foreach ($counts as $purpose => $c) {
            $purposes[] = ['purpose' => $purpose, 'granted' => $c['granted'], 'revoked' => $c['revoked'], 'unknown' => max(0, $total - $c['granted'] - $c['revoked'])];
        }

        return ['total_contacts' => $total, 'purposes' => $purposes];
    }

    /** @return list<array<string, mixed>> the newest consent changes, newest first, with the customer's name and phone (masked unless allowed) */
    public function recent(int $limit = self::RECENT): array
    {
        $changes = Consent::query()->orderByDesc('id')->limit(max(1, min(50, $limit)))->get();
        $contacts = Contact::query()->whereIn('id', $changes->pluck('contact_id')->unique()->values()->all())->get(['id', 'name', 'phone'])->keyBy('id');

        return array_values($changes->map(function (Consent $c) use ($contacts): array {
            $contact = $contacts->get($c->contact_id);

            return [
                ...$c->toApi(),
                'contact' => $contact === null ? null : ['id' => $contact->id, 'name' => $contact->name, 'phone' => PersonalDataMask::phone($contact->phone)],
            ];
        })->all());
    }
}
