<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Modules\Contacts\Application\ConsentCsv;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Bulk opt-in (#76): a list of phone numbers whose owners opted in, with the seller's attestation that they hold the
 * proof. Contacts are created for new numbers; numbers that opted out are never granted again by an import.
 */
final class ConsentImportController
{
    public const MAX_KILOBYTES = 1024;

    public function store(Request $request, ContactConsents $consents): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_KILOBYTES, 'mimes:csv,txt'],
            'purpose' => ['sometimes', Rule::enum(ConsentPurpose::class)],
            'attested' => ['required', 'accepted'],
        ]);
        /** @var UploadedFile $file */
        $file = $data['file'];

        try {
            $csv = ConsentCsv::read((string) $file->get(), WorkspaceLocale::localCallingCode());
        } catch (InvalidArgumentException $e) {
            throw Problem::unprocessable('import-too-large', $e->getMessage(), ['max_rows' => ConsentCsv::MAX_ROWS]);
        }

        $actor = $request->user()?->getAuthIdentifier();
        $result = DB::transaction(fn () => $consents->grantPhones(
            $csv['phones'],
            ConsentPurpose::from($data['purpose'] ?? ConsentPurpose::Marketing->value),
            ConsentSource::CsvImport,
            is_string($actor) ? $actor : null,
            true,
        ), 3);

        return response()->json(['data' => [
            'rows' => $csv['rows'],
            'accepted' => count($csv['phones']),
            'granted' => $result->granted,
            'already_granted' => $result->alreadyGranted,
            'opted_out' => $result->optedOut,
            'duplicates' => $csv['duplicates'],
            'rejected' => $csv['rejected'],
            'errors' => $csv['errors'],
        ]]);
    }
}
