<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Sheets;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Sheets\SheetsClient;
use Modules\Commerce\Application\StoreCallBudget;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * Google: OAuth 2.0 (authorization code, offline access, scope `spreadsheets`) and the Sheets API v4. The refresh token
 * is the store's encrypted access_token; access tokens are cached per store until a minute before they expire. Only
 * Google's fixed hosts are called. System Lab workspaces get the fake client instead (never Google).
 */
final class GoogleSheetsClient implements SheetsClient
{
    private const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const API = 'https://sheets.googleapis.com/v4/spreadsheets';

    public function __construct(private readonly SandboxWorkspaces $sandbox, private readonly FakeSheetsClient $fake) {}

    public function configured(): bool
    {
        return (string) config('commerce.sheets.client_id') !== '' && (string) config('commerce.sheets.client_secret') !== '';
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return self::AUTH.'?'.http_build_query([
            'client_id' => (string) config('commerce.sheets.client_id'), 'redirect_uri' => $redirectUri, 'response_type' => 'code',
            'scope' => (string) config('commerce.sheets.scope'), 'access_type' => 'offline', 'prompt' => 'consent',
            'include_granted_scopes' => 'true', 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(string $code, string $redirectUri): array
    {
        $body = $this->token(['code' => $code, 'redirect_uri' => $redirectUri, 'grant_type' => 'authorization_code']);
        if (! is_string($body['refresh_token'] ?? null)) {
            throw new StoreCallFailed('Google sent no refresh token.', null, false, 'credentials-rejected');
        }

        return ['refresh_token' => $body['refresh_token'], 'account' => null];
    }

    public function spreadsheet(Store $store, string $spreadsheetId): array
    {
        if ($this->sandbox->is($store->workspace_id)) {
            return $this->fake->spreadsheet($store, $spreadsheetId);
        }
        $json = $this->api($store, fn (PendingRequest $h): Response => $h->get(self::API.'/'.rawurlencode($spreadsheetId), ['fields' => 'properties.title,sheets.properties.title']));

        return [
            'title' => (string) data_get($json, 'properties.title', ''),
            'sheets' => array_values(array_map(fn (mixed $s): string => (string) data_get($s, 'properties.title'), (array) ($json['sheets'] ?? []))),
        ];
    }

    public function read(Store $store, string $spreadsheetId, array $ranges): array
    {
        if ($this->sandbox->is($store->workspace_id)) {
            return $this->fake->read($store, $spreadsheetId, $ranges);
        }
        $query = implode('&', array_map(fn (string $r): string => 'ranges='.rawurlencode($r), $ranges)).'&majorDimension=ROWS&valueRenderOption=FORMATTED_VALUE';
        $json = $this->api($store, fn (PendingRequest $h): Response => $h->get(self::API.'/'.rawurlencode($spreadsheetId).'/values:batchGet?'.$query));

        return array_map(
            fn (mixed $vr): array => array_values(array_map(fn (mixed $row): array => array_values(array_map('strval', (array) $row)), (array) data_get($vr, 'values', []))),
            array_values((array) ($json['valueRanges'] ?? [])),
        );
    }

    public function append(Store $store, string $spreadsheetId, string $sheet, array $rows): void
    {
        if ($this->sandbox->is($store->workspace_id)) {
            $this->fake->append($store, $spreadsheetId, $sheet, $rows);

            return;
        }
        $range = rawurlencode("'".str_replace("'", "''", $sheet)."'!A1");
        $this->api($store, fn (PendingRequest $h): Response => $h->post(self::API.'/'.rawurlencode($spreadsheetId)."/values/{$range}:append?valueInputOption=RAW&insertDataOption=INSERT_ROWS", ['values' => $rows]));
    }

    public function update(Store $store, string $spreadsheetId, array $cells): void
    {
        if ($this->sandbox->is($store->workspace_id)) {
            $this->fake->update($store, $spreadsheetId, $cells);

            return;
        }
        $data = [];
        foreach ($cells as $range => $value) {
            $data[] = ['range' => $range, 'values' => [[$value]]];
        }
        $this->api($store, fn (PendingRequest $h): Response => $h->post(self::API.'/'.rawurlencode($spreadsheetId).'/values:batchUpdate', ['valueInputOption' => 'RAW', 'data' => $data]));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed>
     */
    private function api(Store $store, callable $call): array
    {
        // Google allows 60 read and 60 write requests a minute per user: one sync is three or four
        StoreCallBudget::take('sheets', $store->id, 50);
        $token = $this->accessToken($store);
        try {
            $response = $call(Http::withToken($token)->acceptJson()->asJson()->timeout((int) config('commerce.sheets.timeout', 20)));
        } catch (ConnectionException $e) {
            throw new StoreCallFailed('Google unreachable: '.Str::limit($e->getMessage(), 200), 60, false, 'store-unreachable');
        }

        $status = $response->status();
        if ($status === 401) {
            Cache::put(self::cacheKey($store), null, 1);
            throw new StoreCallFailed('Google refused the access token.', 30, false, 'credentials-rejected');
        }
        if ($status === 403) {
            throw new StoreCallFailed('No access to the spreadsheet: '.Str::limit((string) data_get($response->json(), 'error.message', ''), 200), null, false, 'sheet-access-denied');
        }
        if ($status === 404 || ($status === 400 && str_contains((string) data_get($response->json(), 'error.message', ''), 'Unable to parse range'))) {
            throw new StoreCallFailed('Spreadsheet or tab not found.', null, false, 'sheet-not-found');
        }
        if ($status === 429) {
            throw new StoreCallFailed('Google is rate limiting Trik.', 60, false, 'rate-limited');
        }
        if ($response->serverError()) {
            throw new StoreCallFailed('Google unavailable (HTTP '.$status.').', 60, false, 'store-unreachable');
        }
        if ($response->failed()) {
            throw new StoreCallFailed('Google refused (HTTP '.$status.'): '.Str::limit((string) data_get($response->json(), 'error.message', ''), 200), null, false, 'store-error');
        }
        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function accessToken(Store $store): string
    {
        $cached = Cache::get(self::cacheKey($store));
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $body = $this->token(['refresh_token' => (string) $store->access_token, 'grant_type' => 'refresh_token']);
        $token = (string) ($body['access_token'] ?? '');
        Cache::put(self::cacheKey($store), $token, max(60, (int) ($body['expires_in'] ?? 3600) - 60));

        return $token;
    }

    /**
     * @param  array<string, string>  $form
     * @return array<string, mixed>
     */
    private function token(array $form): array
    {
        try {
            $response = Http::asForm()->acceptJson()->timeout((int) config('commerce.sheets.timeout', 20))->post(self::TOKEN, [
                ...$form, 'client_id' => (string) config('commerce.sheets.client_id'), 'client_secret' => (string) config('commerce.sheets.client_secret'),
            ]);
        } catch (ConnectionException $e) {
            throw new StoreCallFailed('Google unreachable: '.Str::limit($e->getMessage(), 200), 60, false, 'store-unreachable');
        }
        if ($response->status() === 400 || $response->status() === 401) {
            // invalid_grant: the seller removed Trik's access in their Google account (or the code expired)
            throw new StoreCallFailed('Google refused the sign-in ('.(string) data_get($response->json(), 'error', 'error').').', null, true, 'credentials-rejected');
        }
        if ($response->failed()) {
            throw new StoreCallFailed('Google token request failed (HTTP '.$response->status().').', 60, false, 'store-unreachable');
        }
        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private static function cacheKey(Store $store): string
    {
        return 'commerce:google-token:'.$store->id;
    }
}
