<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Infrastructure\Models\Contact;

/**
 * Contacts in privacy requests. Redaction clears the name (learned from store orders), the email, the custom
 * attributes and the team's block and flag reasons (free text about the person); the phone
 * stays, because it is the identity of the seller's own WhatsApp conversation with the person, which
 * a store's request doesn't cover. A direct erasure request (`erase`, #293) deletes the contact entirely, with its
 * timeline, consents, conversations, automation runs and touches (foreign keys cascade); its orders were moved to the
 * workspace's erased-customer placeholder first (Orders), so it runs after the other sources. Each opt-out the customer had
 * is kept first as a "do not message" tombstone (OptOutTombstones: a keyed hash of the number, no readable data), so the
 * number comes back opted out if it is ever imported or created again.
 *
 * Merged customers (#273) are one person: a request for any of their phones covers every phone merged with it (the
 * subject grows to all of them), and their merge records lose what they kept (the fields the merge filled, the folded
 * conversation's last message): such a merge can no longer be undone. An erasure deletes the merged rows too (their
 * merge records go with them).
 */
final class ContactsPersonalData implements PersonalDataSource
{
    public function __construct(private readonly OptOutTombstones $tombstones, private readonly ContactExports $exports) {}

    public function name(): string
    {
        return 'contacts';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        if ($subject->phones === []) {
            return $subject;
        }
        $roots = Contact::withMerged()->whereIn('phone', $subject->phones)->get(['id', 'merged_into_id'])
            ->map(fn (Contact $c): string => $c->merged_into_id ?? $c->id)->unique()->values()->all();
        if ($roots === []) {
            return $subject;
        }
        $phones = Contact::withMerged()->where(fn ($q) => $q->whereIn('id', $roots)->orWhereIn('merged_into_id', $roots))->pluck('phone')->all();

        return $subject->withPhones(array_values(array_map('strval', $phones)));
    }

    public function export(DataSubject $subject): array
    {
        if ($subject->phones === []) {
            return [];
        }

        return array_values(Contact::withMerged()->whereIn('phone', $subject->phones)->orderBy('created_at')->get()
            ->map(fn (Contact $c): array => [
                'phone' => $c->phone, 'name' => $c->name, 'email' => $c->email, 'language' => $c->language,
                'attributes' => $c->customAttributes(), 'blocked' => $c->blocked_at !== null, 'created_at' => $c->created_at?->toIso8601String(),
            ])
            ->all());
    }

    public function redact(DataSubject $subject): int
    {
        if ($subject->erase) {
            $phones = array_values(array_diff($subject->phones, [ContactDirectory::ERASED_PHONE]));
            if ($phones === []) {
                return 0;
            }
            // their opt-outs outlive them as "do not message" tombstones (a keyed hash, no readable data; owner decision
            // 2026-12-18), in the same transaction as the deletion. The contacts are locked first: a STOP arriving now
            // (ContactConsents' bulk writes lock the contact's row) is either committed before the tombstones read the
            // ledger, or waits for the erasure and then creates the contact again, opted out; without the lock, one
            // committed between the read and the deletion would be deleted with the ledger and never tombstoned.
            $found = Contact::withMerged()->whereIn('phone', $phones)->orderByRaw(ContactConsents::LOCK_ORDER)->lockForUpdate()->pluck('id')->all();
            $this->tombstones->bury($phones);
            if ($found !== []) {
                $this->exports->forgetFiles(); // CSV files made before still name the customer
            }

            return (int) Contact::withMerged()->whereIn('phone', $phones)->delete();
        }

        $count = 0;
        $found = false;
        foreach (array_chunk($subject->phones, 1000) as $phones) {
            $ids = Contact::withMerged()->whereIn('phone', $phones)->pluck('id')->all();
            if ($ids !== []) {
                $found = true;
                DB::table('contacts_merges')->where(fn ($q) => $q->whereIn('target_id', $ids)->orWhereIn('source_id', $ids))
                    ->update(['filled' => DB::raw("jsonb_set(filled, '{fields}', '{}'::jsonb)"), 'moved' => DB::raw("moved #- '{conversation,snapshot}'"), 'undo_until' => now()]);
            }
            $count += Contact::withMerged()->whereIn('phone', $phones)
                ->where(fn ($q) => $q->whereNotNull('name')->orWhereNotNull('email')->orWhereRaw("attributes <> '{}'::jsonb")->orWhereNotNull('blocked_reason')->orWhereNotNull('flag_reason'))
                ->update(['name' => null, 'email' => null, 'attributes' => '{}', 'blocked_reason' => null, 'flag_reason' => null, 'updated_at' => now()]);
        }

        if ($found) {
            $this->exports->forgetFiles();
        }

        return $count;
    }
}
