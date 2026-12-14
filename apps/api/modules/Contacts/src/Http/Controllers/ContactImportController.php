<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Modules\Contacts\Application\ContactImports;
use Modules\Contacts\Infrastructure\Models\ContactImport;

/** Contact import from CSV (#55): dry run, in the request, or queued for big files. */
final class ContactImportController
{
    public function index(ContactImports $imports): JsonResponse
    {
        return response()->json(['data' => ContactImport::query()->orderByDesc('created_at')->limit(20)->get()
            ->map(fn (ContactImport $i): array => $imports->present($i))->values()->all()]);
    }

    public function store(Request $request, ContactImports $imports, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.(int) config('contacts.imports.max_kilobytes', 5120), 'mimes:csv,txt'],
            'dry_run' => ['sometimes', 'boolean'],
            'overwrite' => ['sometimes', 'boolean'],
            'marketing_consent' => ['sometimes', 'boolean'],
            'attested' => ['sometimes', 'boolean'],
        ]);
        // overwriting what the team typed is an edit: the import permission alone (marketers) only adds and fills blanks
        if ((bool) ($data['overwrite'] ?? false) && ! Gate::allows('contacts.contacts.update')) {
            throw Problem::forbidden('missing-permission', 'Overwriting existing contacts needs the contacts.contacts.update permission.');
        }
        $consent = (bool) ($data['marketing_consent'] ?? false);
        if ($consent) {
            // the consent ledger's own rules: its permission, its feature, and the seller's attestation
            if (! Gate::allows('contacts.consent.manage')) {
                throw Problem::forbidden('missing-permission', 'Granting marketing consent needs the contacts.consent.manage permission.');
            }
            if (! Features::enabled('campaigns', $tenant->require())) {
                throw Problem::invalid(['marketing_consent' => ['Consent is recorded with Campaigns, which is not on for this workspace yet.']]);
            }
            if (! (bool) ($data['attested'] ?? false)) {
                throw Problem::invalid(['attested' => ['Confirm you have opt-in proof for every number.']]);
            }
        }
        /** @var UploadedFile $file */
        $file = $data['file'];
        $actor = $request->user()?->getAuthIdentifier();

        [$status, $report] = $imports->run((string) $file->get(), (bool) ($data['dry_run'] ?? false), [
            'overwrite' => (bool) ($data['overwrite'] ?? false),
            'marketing_consent' => $consent,
        ], is_string($actor) ? $actor : null);

        return response()->json(['data' => $report], $status);
    }
}
