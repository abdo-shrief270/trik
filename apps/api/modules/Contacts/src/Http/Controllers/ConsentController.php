<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Privacy\PersonalDataMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Contacts\Application\ConsentState;
use Modules\Contacts\Application\ConsentSummary;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentChannel;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentRules;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Domain\ConsentStatus;
use Modules\Contacts\Infrastructure\Models\Consent;
use Modules\Contacts\Infrastructure\Models\Contact;

/** A contact's consent (#76): the current state per purpose, its history, and setting it by hand. */
final class ConsentController
{
    /** The workspace's consent at a glance (W33): counts per purpose and the latest changes. */
    public function summary(ConsentSummary $summary): JsonResponse
    {
        return response()->json(['data' => [...$summary->counts(), 'recent' => $summary->recent()]]);
    }

    public function show(string $contact, ContactConsents $consents): JsonResponse
    {
        return response()->json(['data' => $this->present(Contact::query()->findOrFail($contact), $consents)]);
    }

    /**
     * Grant (the seller attests the customer opted in) or revoke, for one purpose. Repeating the current state writes
     * nothing. A team member may grant again after a revocation, a stop word included (the customer opted in again).
     */
    public function update(Request $request, string $contact, ContactConsents $consents): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['sometimes', Rule::enum(ConsentChannel::class)],
            'purpose' => ['required', Rule::enum(ConsentPurpose::class)],
            'status' => ['required', Rule::in([ConsentStatus::Granted->value, ConsentStatus::Revoked->value])],
            'attested' => ['required_if:status,granted', 'boolean', 'accepted_if:status,granted'],
        ]);
        $model = Contact::query()->findOrFail($contact);
        $channel = ConsentChannel::from($data['channel'] ?? ConsentChannel::WhatsApp->value);
        $purpose = ConsentPurpose::from($data['purpose']);
        $actor = self::userId($request);

        $data['status'] === ConsentStatus::Granted->value
            ? $consents->grant($model->id, $purpose, ConsentSource::Manual, $actor, true, $channel)
            : $consents->revoke($model->id, $purpose, ConsentSource::Manual, $actor, $channel);

        return response()->json(['data' => $this->present($model, $consents)]);
    }

    /** Every change, newest first. */
    public function history(Request $request, string $contact): JsonResponse
    {
        $model = Contact::query()->findOrFail($contact);
        $page = Consent::query()->where('contact_id', $model->id)
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        return CursorPage::response($page, fn (Consent $c): array => $c->toApi());
    }

    /** @return array<string, mixed> */
    private function present(Contact $contact, ContactConsents $consents): array
    {
        $states = $consents->current($contact->id);

        return [
            'contact' => ['id' => $contact->id, 'name' => $contact->name, 'phone' => PersonalDataMask::phone($contact->phone)],
            'states' => array_values(array_map(fn (ConsentState $s): array => $s->toApi(), $states)),
            'may_receive' => array_combine(
                array_map(fn (ConsentPurpose $p): string => $p->value, ConsentPurpose::cases()),
                array_map(fn (ConsentPurpose $p): bool => ConsentRules::mayReceive($p, $states['marketing']->status, $states['utility']->status), ConsentPurpose::cases()),
            ),
        ];
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
