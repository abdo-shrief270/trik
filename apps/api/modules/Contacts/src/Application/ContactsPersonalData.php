<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Modules\Contacts\Infrastructure\Models\Contact;

/**
 * Contacts in privacy requests. Redaction clears the name (learned from store orders), the email, the custom
 * attributes and the team's block and flag reasons (free text about the person); the phone
 * stays, because it is the identity of the seller's own WhatsApp conversation with the person, which
 * a store's request doesn't cover. A direct erasure request (`erase`, #293) deletes the contact entirely, with its
 * timeline, consents, conversations, automation runs and touches (foreign keys cascade); its orders were moved to the
 * workspace's erased-customer placeholder first (Orders), so it runs after the other sources.
 */
final class ContactsPersonalData implements PersonalDataSource
{
    public function name(): string
    {
        return 'contacts';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        if ($subject->phones === []) {
            return [];
        }

        return array_values(Contact::query()->whereIn('phone', $subject->phones)->orderBy('created_at')->get()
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

            return $phones === [] ? 0 : (int) Contact::query()->whereIn('phone', $phones)->delete();
        }

        $count = 0;
        foreach (array_chunk($subject->phones, 1000) as $phones) {
            $count += Contact::query()->whereIn('phone', $phones)
                ->where(fn ($q) => $q->whereNotNull('name')->orWhereNotNull('email')->orWhereRaw("attributes <> '{}'::jsonb")->orWhereNotNull('blocked_reason')->orWhereNotNull('flag_reason'))
                ->update(['name' => null, 'email' => null, 'attributes' => '{}', 'blocked_reason' => null, 'flag_reason' => null, 'updated_at' => now()]);
        }

        return $count;
    }
}
