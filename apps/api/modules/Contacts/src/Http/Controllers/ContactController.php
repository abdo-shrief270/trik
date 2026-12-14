<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Http\QueryFlag;
use App\Support\Privacy\PersonalDataMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Contacts\Application\ContactProfile;
use Modules\Contacts\Application\ContactTimeline;
use Modules\Contacts\Application\ManageContact;
use Modules\Contacts\Domain\ContactLanguage;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Inbox\Application\ConversationReader;
use Modules\WhatsApp\Domain\PhoneNumber;

final class ContactController
{
    /**
     * The workspace's contacts, newest first (#91). `?phone=` as typed (local `010…`, `+20…`, `0020…`, Arabic-Indic or
     * Persian digits) matches the start of the stored digits; a whole number matches itself; it needs contacts.pii.view
     * (#85). `?blocked=1`: the block list (#72). Each item carries its inbox conversation (one more query for the page).
     * Phones and emails are masked without contacts.pii.view.
     */
    public function index(Request $request, ConversationReader $conversations): JsonResponse
    {
        $request->validate(['phone' => ['sometimes', 'string', 'max:40'], 'blocked' => QueryFlag::rules()]);
        $phone = null;
        if ($request->filled('phone')) {
            PersonalDataMask::guardPhoneSearch(); // #85: a prefix search would unmask the number digit by digit
            $phone = self::phonePrefix($request->string('phone')->toString());
        }

        // rows, not models: a model's date turns into a cursor without its microseconds, and contacts created in one
        // statement share the same second
        $page = Contact::query()->toBase()
            // a byte-wise range, not `like`: under row-level security only leakproof operators reach the index
            // (contacts_contacts_phone_prefix_idx); digits only, so `:` (the byte after `9`) closes the range
            ->when($phone !== null, fn ($q) => $q->whereRaw('phone ~>=~ ? and phone ~<~ ?', [$phone, $phone.':']))
            ->when($request->boolean('blocked'), fn ($q) => $q->whereNotNull('blocked_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), ['id', 'name', 'phone', 'email', 'blocked_at', 'created_at'], cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        $ids = array_values(array_map(fn (object $row): string => (string) ((array) $row)['id'], $page->items()));
        $threads = $conversations->forContacts($ids);

        $reveal = PersonalDataMask::reveals(); // #85: masked without contacts.pii.view

        return CursorPage::response($page, function (object $row) use ($threads, $reveal): array {
            $c = (array) $row;
            $id = (string) $c['id'];

            return [
                'id' => $id,
                'name' => isset($c['name']) ? (string) $c['name'] : null,
                'phone' => (string) PersonalDataMask::phone((string) $c['phone'], $reveal),
                'email' => isset($c['email']) ? PersonalDataMask::email((string) $c['email'], $reveal) : null,
                'blocked' => isset($c['blocked_at']),
                'conversation_id' => $threads[$id][0]['id'] ?? null,
                'created_at' => isset($c['created_at']) ? Carbon::parse((string) $c['created_at'])->utc()->toIso8601String() : null,
            ];
        });
    }

    /** The unified profile (#73). */
    public function show(string $contact, ContactProfile $profile): JsonResponse
    {
        return self::profile(self::find($contact), $profile);
    }

    /** Name, email, language and custom attributes (#73); the phone never changes. */
    public function update(Request $request, string $contact, ManageContact $manage, ContactProfile $profile): JsonResponse
    {
        /** @var array{name?: string|null, email?: string|null, language?: string|null, attributes?: array<string, mixed>} $data */
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:254'],
            'language' => ['sometimes', 'nullable', Rule::in(ContactLanguage::CODES)],
            'attributes' => ['sometimes', 'array', 'max:'.(int) config('contacts.attributes.max', 50)],
        ]);
        if (isset($data['email'])) {
            $data['email'] = mb_strtolower($data['email']);
        }

        return self::profile($manage->update(self::find($contact)->id, $data, self::userId($request)), $profile);
    }

    /** Block (#72): nothing automatic goes to the customer, their conversation leaves the default inbox list. */
    public function block(Request $request, string $contact, ManageContact $manage, ContactProfile $profile): JsonResponse
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return self::profile($manage->block(self::find($contact)->id, $data['reason'] ?? null, self::userId($request)), $profile);
    }

    public function unblock(Request $request, string $contact, ManageContact $manage, ContactProfile $profile): JsonResponse
    {
        return self::profile($manage->unblock(self::find($contact)->id, self::userId($request)), $profile);
    }

    /** A manual risk flag (#79), with a reason. */
    public function flag(Request $request, string $contact, ManageContact $manage, ContactProfile $profile): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:1', 'max:500']]);

        return self::profile($manage->flag(self::find($contact)->id, (string) $data['reason'], self::userId($request)), $profile);
    }

    public function unflag(Request $request, string $contact, ManageContact $manage, ContactProfile $profile): JsonResponse
    {
        return self::profile($manage->unflag(self::find($contact)->id, self::userId($request)), $profile);
    }

    /** The activity timeline (#77), newest first. */
    public function timeline(Request $request, string $contact, ContactTimeline $timeline): JsonResponse
    {
        $perPage = CursorPage::perPage($request);
        $page = $timeline->page(self::find($contact), CursorPage::cursor($request, ['at' => 'datetime', 'id' => 'uuid']), $perPage, Gate::allows('inbox.conversations.view'));

        return response()->json(['data' => $page['items'], 'meta' => ['per_page' => $perPage, 'next_cursor' => $page['next'], 'prev_cursor' => null]]);
    }

    public static function profile(Contact $contact, ContactProfile $profile): JsonResponse
    {
        return response()->json(['data' => $profile->present($contact, Gate::allows('orders.orders.view'), Gate::allows('contacts.consent.view'))]);
    }

    private static function find(string $id): Contact
    {
        return (Str::isUuid($id) ? Contact::query()->find($id) : null) ?? throw Problem::notFound();
    }

    private static function phonePrefix(string $typed): string
    {
        return PhoneNumber::searchPrefix($typed, (string) config('whatsapp.default_country_code', '20'))
            ?? throw Problem::invalid(['phone' => ['Type at least 4 digits of the phone number.']]);
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
