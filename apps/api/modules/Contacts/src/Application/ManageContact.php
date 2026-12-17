<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use Illuminate\Support\Facades\DB;
use Modules\Contacts\Infrastructure\Models\Contact;

/**
 * Team changes to a contact: profile edits (#73), block (#72), manual risk flag (#79). Each writes the contact, an entry on
 * its timeline and one in the audit log (field names, never values), in one transaction; a change to nothing writes nothing.
 */
final class ManageContact
{
    public function __construct(private readonly ContactAttributes $attributes, private readonly ContactActivity $activity) {}

    /**
     * @param  array{name?: string|null, email?: string|null, language?: string|null, attributes?: array<string, mixed>}  $data
     */
    public function update(string $contactId, array $data, ?string $actorId): Contact
    {
        $change = isset($data['attributes']) ? $this->attributes->check($data['attributes']) : null;

        return DB::transaction(function () use ($contactId, $data, $change, $actorId): Contact {
            $contact = Contact::query()->lockForUpdate()->findOrFail($contactId);
            foreach (['name', 'email', 'language'] as $field) {
                if (array_key_exists($field, $data)) {
                    $value = $data[$field];
                    $contact->setAttribute($field, is_string($value) && trim($value) !== '' ? trim($value) : null);
                }
            }
            $changed = array_keys($contact->getDirty());
            if ($change !== null) {
                $stored = $contact->customAttributes();
                $next = array_diff_key([...$stored, ...$change['set']], array_flip($change['unset']));
                if ($next != $stored) {
                    $contact->setAttribute('attributes', $next);
                    $changed[] = 'attributes';
                }
            }
            if ($changed === []) {
                return $contact;
            }
            $contact->save();
            $this->activity->record($contact->id, 'updated', $actorId, ['fields' => $changed]);
            $this->activity->audit('contacts.contact_updated', $actorId, ['contact_id' => $contact->id, 'fields' => $changed]);

            PublicContact::announceUpdate($contact, 'updated');

            return $contact;
        });
    }

    public function block(string $contactId, ?string $reason, ?string $actorId): Contact
    {
        return DB::transaction(function () use ($contactId, $reason, $actorId): Contact {
            $contact = Contact::query()->lockForUpdate()->findOrFail($contactId);
            $reason = self::reason($reason);
            if ($contact->blocked_at !== null && $contact->blocked_reason === $reason) {
                return $contact;
            }
            $contact->forceFill(['blocked_at' => $contact->blocked_at ?? now(), 'blocked_by' => $actorId, 'blocked_reason' => $reason])->save();
            // the reason (free text about the person) stays on the contact, where privacy redaction clears it: never in
            // the append-only contacts_events, which nobody can update
            $this->activity->record($contact->id, 'blocked', $actorId);
            $this->activity->audit('contacts.contact_blocked', $actorId, ['contact_id' => $contact->id]);

            PublicContact::announceUpdate($contact, 'blocked');

            return $contact;
        });
    }

    public function unblock(string $contactId, ?string $actorId): Contact
    {
        return DB::transaction(function () use ($contactId, $actorId): Contact {
            $contact = Contact::query()->lockForUpdate()->findOrFail($contactId);
            if ($contact->blocked_at === null) {
                return $contact;
            }
            $contact->forceFill(['blocked_at' => null, 'blocked_by' => null, 'blocked_reason' => null])->save();
            $this->activity->record($contact->id, 'unblocked', $actorId);
            $this->activity->audit('contacts.contact_unblocked', $actorId, ['contact_id' => $contact->id]);

            PublicContact::announceUpdate($contact, 'unblocked');

            return $contact;
        });
    }

    public function flag(string $contactId, string $reason, ?string $actorId): Contact
    {
        return DB::transaction(function () use ($contactId, $reason, $actorId): Contact {
            $contact = Contact::query()->lockForUpdate()->findOrFail($contactId);
            $reason = self::reason($reason);
            if ($contact->flagged_at !== null && $contact->flag_reason === $reason) {
                return $contact;
            }
            $contact->forceFill(['flagged_at' => $contact->flagged_at ?? now(), 'flagged_by' => $actorId, 'flag_reason' => $reason])->save();
            $this->activity->record($contact->id, 'flagged', $actorId); // the reason stays on the contact (see block)
            $this->activity->audit('contacts.contact_flagged', $actorId, ['contact_id' => $contact->id]);

            PublicContact::announceUpdate($contact, 'flagged');

            return $contact;
        });
    }

    public function unflag(string $contactId, ?string $actorId): Contact
    {
        return DB::transaction(function () use ($contactId, $actorId): Contact {
            $contact = Contact::query()->lockForUpdate()->findOrFail($contactId);
            if ($contact->flagged_at === null) {
                return $contact;
            }
            $contact->forceFill(['flagged_at' => null, 'flagged_by' => null, 'flag_reason' => null])->save();
            $this->activity->record($contact->id, 'unflagged', $actorId);
            $this->activity->audit('contacts.contact_unflagged', $actorId, ['contact_id' => $contact->id]);

            PublicContact::announceUpdate($contact, 'unflagged');

            return $contact;
        });
    }

    private static function reason(?string $reason): ?string
    {
        $reason = $reason === null ? '' : trim($reason);

        return $reason === '' ? null : mb_substr($reason, 0, 500);
    }
}
