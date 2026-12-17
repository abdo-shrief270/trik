<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\PublicApi;

use App\Support\Developer\PublicInput;
use App\Support\Http\CursorPage;
use App\Support\Http\KeyIdempotency;
use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\ManageContact;
use Modules\Contacts\Application\PublicContact;
use Modules\Contacts\Domain\ContactLanguage;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Customers through the public API (#284): list, read, create (or find by phone) and update. Scopes `contacts:read`
 * and `contacts:write`; phones and emails masked without `contacts.pii`. Blocking and flags stay in the app.
 */
final class PublicContactsController
{
    public function index(Request $request): JsonResponse
    {
        $in = PublicInput::query($request, ['phone' => ['sometimes', 'string', 'max:32'], 'updated_since' => PublicInput::sinceRule(), 'blocked' => ['sometimes', 'in:true,false,1,0']]);
        if (isset($in['phone'])) {
            // an exact phone filter would unmask a masked number in 10,000 tries: only for keys that see phones (403 pii-required)
            PersonalDataMask::guardPhoneSearch();
        }
        $phone = isset($in['phone']) ? self::phone((string) $in['phone']) : null;
        $since = PublicInput::since($in['updated_since'] ?? null);

        $page = Contact::query()
            ->when($phone !== null, fn ($q) => $q->where('phone', $phone))
            ->when($since !== null, fn ($q) => $q->where('updated_at', '>=', $since))
            ->when(isset($in['blocked']), fn ($q) => in_array($in['blocked'], ['true', '1'], true) ? $q->whereNotNull('blocked_at') : $q->whereNull('blocked_at'))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (Contact $c): array => PublicContact::present($c));
    }

    public function show(string $contact): JsonResponse
    {
        return response()->json(['data' => PublicContact::present(self::find($contact))]);
    }

    /** Find or create the customer with this phone, then apply the other fields. 201 when new, 200 when found. */
    public function store(Request $request, ContactDirectory $directory, ManageContact $manage, KeyIdempotency $idempotency): JsonResponse
    {
        $caller = PublicInput::caller($request);

        return $idempotency->run($request, 'developer:idem:', $caller->workspaceId.'|'.($caller->sandbox ? 'test' : 'live'), 'public-api', function () use ($request, $directory, $manage, $caller): JsonResponse {
            $data = PublicInput::validate($request->all(), ['phone' => ['required', 'string', 'max:32'], ...self::fields()], ['phone', 'name', 'email', 'language', 'attributes']);
            $phone = self::phone((string) $data['phone']);
            $existing = $directory->idForPhone($phone);
            if ($caller->sandbox) {
                // the sandbox checks and answers, and writes nothing; without contacts.pii it doesn't say whether the
                // number is a customer either (a sandbox key must not become a silent "is this number known?" oracle)
                $reveal = $existing !== null && $caller->revealsPersonalData();

                return response()->json(['data' => $reveal ? PublicContact::present(self::find($existing)) : ['id' => null, 'phone' => PersonalDataMask::phone($phone), 'sandbox' => true]], $reveal ? 200 : 201);
            }
            $id = $existing ?? $directory->resolve([$phone => null])[$phone];
            unset($data['phone']);
            $contact = $data === [] ? self::find($id) : $manage->update($id, self::lower($data), null);

            return response()->json(['data' => PublicContact::present($contact)], $existing !== null ? 200 : 201);
        }, 'Send an Idempotency-Key header, the same on retries of one customer.');
    }

    public function update(Request $request, string $contact, ManageContact $manage): JsonResponse
    {
        $model = self::find($contact);
        $data = PublicInput::validate($request->all(), self::fields(), ['name', 'email', 'language', 'attributes']);
        if (PublicInput::caller($request)->sandbox) {
            return response()->json(['data' => PublicContact::present($model)]);
        }

        return response()->json(['data' => PublicContact::present($data === [] ? $model : $manage->update($model->id, self::lower($data), null))]);
    }

    /** @return array<string, mixed> */
    private static function fields(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:254'],
            'language' => ['sometimes', 'nullable', Rule::in(ContactLanguage::CODES)],
            'attributes' => ['sometimes', 'array', 'max:'.(int) config('contacts.attributes.max', 50)],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function lower(array $data): array
    {
        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = mb_strtolower($data['email']);
        }

        return $data;
    }

    private static function phone(string $raw): string
    {
        try {
            return PhoneNumber::fromString($raw, WorkspaceLocale::localCallingCode())->digits;
        } catch (\InvalidArgumentException) {
            throw Problem::unprocessable('invalid-phone', 'That is not a valid phone number. Use the international form: +201012345678.');
        }
    }

    private static function find(string $id): Contact
    {
        return Contact::query()->whereKey($id)->first() ?? throw Problem::notFound();
    }
}
