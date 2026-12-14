<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\WhatsApp\Domain\PhoneNumber;

final class ContactController
{
    /**
     * The workspace's contacts, newest first (#91). `?phone=` as typed (local `010…`, `+20…`, `0020…`, Arabic-Indic or
     * Persian digits) matches the start of the stored digits; a whole number matches itself. Needs contacts.pii.view.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['phone' => ['sometimes', 'string', 'max:40']]);
        $phone = null;
        if ($request->filled('phone')) {
            PersonalDataMask::guardPhoneSearch(); // #85: a prefix search would unmask the number digit by digit
            $phone = PhoneNumber::searchPrefix($request->string('phone')->toString(), (string) config('whatsapp.default_country_code', '20'))
                ?? throw Problem::invalid(['phone' => ['Type at least 4 digits of the phone number.']]);
        }

        // rows, not models: a model's date turns into a cursor without its microseconds, and contacts created in one
        // statement share the same second
        $page = Contact::query()->toBase()
            // a byte-wise range, not `like`: under row-level security only leakproof operators reach the index
            // (contacts_contacts_phone_prefix_idx); digits only, so `:` (the byte after `9`) closes the range
            ->when($phone !== null, fn ($q) => $q->whereRaw('phone ~>=~ ? and phone ~<~ ?', [$phone, $phone.':']))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), ['id', 'name', 'phone', 'created_at'], cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        $reveal = PersonalDataMask::reveals(); // #85: masked without contacts.pii.view

        return CursorPage::response($page, function (object $row) use ($reveal): array {
            $c = (array) $row;

            return [
                'id' => (string) $c['id'],
                'name' => isset($c['name']) ? (string) $c['name'] : null,
                'phone' => (string) PersonalDataMask::phone((string) $c['phone'], $reveal),
                'created_at' => isset($c['created_at']) ? Carbon::parse((string) $c['created_at'])->utc()->toIso8601String() : null,
            ];
        });
    }
}
