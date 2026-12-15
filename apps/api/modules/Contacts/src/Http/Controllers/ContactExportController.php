<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Contacts\Application\ContactActivity;
use Modules\Contacts\Application\ContactExports;
use Modules\Contacts\Infrastructure\Models\ContactExport;
use Modules\WhatsApp\Domain\PhoneNumber;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Contact export to CSV (#78): owners and admins, built in the queue, downloaded signed in. */
final class ContactExportController
{
    public function index(ContactExports $exports): JsonResponse
    {
        return response()->json(['data' => ContactExport::query()->orderByDesc('created_at')->limit(20)->get()
            ->map(fn (ContactExport $e): array => $exports->present($e))->values()->all()]);
    }

    public function store(Request $request, ContactExports $exports): JsonResponse
    {
        $data = $request->validate(['blocked' => ['sometimes', 'boolean'], 'phone' => ['sometimes', 'string', 'max:40']]);
        $filters = [];
        if (array_key_exists('blocked', $data)) {
            $filters['blocked'] = (bool) $data['blocked'];
        }
        if (isset($data['phone']) && $data['phone'] !== '') {
            PersonalDataMask::guardPhoneSearch(); // #85: like the list, a phone filter needs contacts.pii.view
            $filters['phone'] = PhoneNumber::searchPrefix((string) $data['phone'], (string) config('whatsapp.default_country_code', '20'))
                ?? throw Problem::invalid(['phone' => ['Type at least 4 digits of the phone number.']]);
        }

        return response()->json(['data' => $exports->present($exports->request((string) $request->user()?->getAuthIdentifier(), $filters))], 202);
    }

    public function download(Request $request, string $export, ContactActivity $activity): StreamedResponse
    {
        $found = Str::isUuid($export) ? ContactExport::query()->find($export) : null;
        if ($found === null) {
            throw Problem::notFound();
        }
        if ($found->status !== 'ready' || $found->path === null || ($found->expires_at !== null && $found->expires_at->isPast())) {
            throw Problem::make(410, 'export-unavailable', 'This export is not ready or has expired.');
        }
        $actor = $request->user()?->getAuthIdentifier();
        $activity->audit('contacts.export_downloaded', is_string($actor) ? $actor : null, ['export_id' => $found->id]);

        return Storage::disk($found->disk)->download($found->path, 'trik-contacts-'.$found->created_at?->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }
}
