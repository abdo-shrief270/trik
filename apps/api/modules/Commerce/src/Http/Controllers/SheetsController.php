<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\Sheets\SheetColumns;
use Modules\Commerce\Application\Sheets\SheetSetup;
use Modules\Commerce\Application\Sheets\SheetsInstall;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\StorePresenter;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Http\ConsentErrorPage;
use Modules\Commerce\Infrastructure\Models\Store;
use Symfony\Component\HttpFoundation\Response;

/**
 * Google Sheets (#120).
 *  - POST /v1/commerce/sheets/connect          Google's consent page
 *  - GET  /webhooks/google/oauth/callback      Google's redirect back (state + code), then to the settings screen
 *  - PUT  /v1/commerce/stores/{store}/sheet    the spreadsheet, tab, columns and language
 */
final class SheetsController
{
    public function __construct(private readonly StorePresenter $presenter) {}

    public function connect(Request $request, SheetsInstall $install, TenantContext $tenant): JsonResponse
    {
        if (! $install->configured()) {
            throw Problem::make(503, 'sheets-not-configured', 'Google Sheets isn\'t set up on this Trik server yet.');
        }

        // the consent is bound to this browser: Google's redirect back refuses without the cookie (#564 review)
        [$hash, $cookie] = BrowserBinding::issue(BrowserBinding::SHEETS, SheetsInstall::maxAge());

        return response()->json(['data' => ['authorize_url' => $install->start($tenant->require(), (string) $request->user()?->getAuthIdentifier(), $hash)]])
            ->withCookie($cookie);
    }

    public function callback(Request $request, SheetsInstall $install): Response
    {
        $web = rtrim((string) config('app.frontend_url'), '/').'/settings/stores';
        $state = $request->query('state');
        $code = $request->query('code');
        $error = $request->query('error');
        try {
            $store = $install->finish(is_string($state) ? $state : '', is_string($code) ? $code : null, is_string($error) ? $error : null, BrowserBinding::nonce($request, BrowserBinding::SHEETS));
        } catch (InstallFailed $e) {
            if ($e->reason === 'browser-mismatch') {
                return ConsentErrorPage::response(BrowserBinding::SHEETS);
            }

            return redirect()->away($web.'?'.http_build_query(['sheets_error' => $e->reason]))->withCookie(BrowserBinding::forget(BrowserBinding::SHEETS));
        }

        return redirect()->away($web.'?'.http_build_query(['sheets' => 'connected', 'store' => $store->id]))->withCookie(BrowserBinding::forget(BrowserBinding::SHEETS));
    }

    public function setUp(Request $request, string $store, SheetSetup $setup): JsonResponse
    {
        $model = Str::isUuid($store) ? Store::query()->find($store) : null;
        if ($model === null) {
            throw Problem::notFound('store-not-found', 'No such store.');
        }
        if ($model->platform !== Platform::Sheets) {
            throw Problem::conflict('not-a-sheet-store', 'Only Google Sheets stores have a spreadsheet.');
        }
        $data = $request->validate([
            'spreadsheet' => ['required', 'string', 'max:500'],
            'sheet' => ['required', 'string', 'min:1', 'max:100'],
            'columns' => ['required', 'array:'.implode(',', SheetColumns::FIELDS)],
            'columns.*' => ['string', 'regex:/^[A-Z]{1,2}$/'],
            'language' => ['sometimes', 'in:ar,en'],
        ]);
        $id = SheetSetup::spreadsheetId($data['spreadsheet']);
        if ($id === null) {
            throw Problem::invalid(['spreadsheet' => ['Paste the spreadsheet\'s link (docs.google.com/spreadsheets/d/…).']]);
        }
        /** @var array<string, string> $columns */
        $columns = $data['columns'];
        if (($problem = SheetColumns::problem($columns)) !== null) {
            throw Problem::invalid(['columns' => [$problem]]);
        }

        return response()->json(['data' => $this->presenter->present($setup->apply($model, $id, trim($data['sheet']), $columns, $data['language'] ?? 'ar'))]);
    }
}
