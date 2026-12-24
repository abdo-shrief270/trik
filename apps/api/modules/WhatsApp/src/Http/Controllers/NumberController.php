<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Inbox\TeamDirectory;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\DisconnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\MetaApps;
use Modules\WhatsApp\Application\NumberAlerts;
use Modules\WhatsApp\Application\NumberHealth;
use Modules\WhatsApp\Application\NumberLimits;
use Modules\WhatsApp\Application\OwnMetaApp;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendTestMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\NumberAlert;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\AuditLog;
use Symfony\Component\HttpFoundation\Response;

final class NumberController
{
    public function index(Request $request, ProviderRegistry $providers, NumberLimits $limits, TenantContext $tenant, MetaApps $apps): JsonResponse
    {
        $numbers = WhatsAppNumber::query()->orderBy('created_at')->orderBy('id')->get();
        // alerts of the last 7 days per number (#54) the caller hasn't dismissed, one query
        $alerts = NumberAlert::query()->where('created_at', '>', now()->subDays(7))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('whatsapp_number_alert_dismissals as d')
                ->whereColumn('d.alert_id', 'whatsapp_number_alerts.id')->where('d.user_id', self::userId($request)))
            ->selectRaw('number_id, count(*) as n')->groupBy('number_id')->pluck('n', 'number_id');

        $described = $apps->describe($numbers);

        return response()->json([
            'data' => $numbers->map(fn (WhatsAppNumber $n): array => [
                ...$n->toApi(),
                'capabilities' => $this->capabilities($providers, $n),
                ...$described[$n->id],
                'recent_alerts' => (int) ($alerts[$n->id] ?? 0),
            ])->values(),
            // how many more numbers the workspace may connect (#267): its plan's numbers, or Trik's ceiling
            'meta' => ['limit' => $limits->usage($tenant->require())],
        ]);
    }

    /** Label, colour and default team (#267). Only the fields sent change. */
    public function update(Request $request, string $number, TeamDirectory $teams, AuditLog $audit, MetaApps $apps): JsonResponse
    {
        $model = $this->find($number);
        $data = $request->validate([
            'label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'default_team_id' => ['sometimes', 'nullable', 'uuid'],
            // the Meta catalogue on the number's WABA (#66): product cards are sent from it when set
            'catalog_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,64}\z/'],
        ]);
        // a team of this workspace only (row-level security: another workspace's team doesn't exist here)
        if (($data['default_team_id'] ?? null) !== null && ! $teams->exists($data['default_team_id'])) {
            throw Problem::invalid(['default_team_id' => ['No such team.']]);
        }
        if (isset($data['color'])) {
            $data['color'] = strtolower($data['color']);
        }
        if (array_key_exists('label', $data) && is_string($data['label'])) {
            $data['label'] = trim($data['label']) === '' ? null : trim($data['label']);
        }
        $before = array_intersect_key($model->only(['label', 'color', 'default_team_id', 'catalog_id']), $data);
        $model->forceFill($data)->save();
        $audit->workspace($model->workspace_id, 'whatsapp.number_updated', (string) $request->user()?->getAuthIdentifier(), null, ['number_id' => $model->id, 'before' => $before, 'after' => $data]);

        return response()->json(['data' => [...$model->toApi(), ...$apps->describe([$model])[$model->id]]]);
    }

    /** The number health panel (#54). */
    public function health(Request $request, string $number, NumberHealth $health): JsonResponse
    {
        return response()->json(['data' => $health->present($this->find($number), self::userId($request))]);
    }

    /** Hides one of the number's alerts for the caller only (#556): the others still see it. */
    public function dismissAlert(Request $request, string $number, string $alert, NumberAlerts $alerts): Response
    {
        $model = $this->find($number);
        $row = Str::isUuid($alert) ? NumberAlert::query()->where('number_id', $model->id)->whereKey($alert)->first() : null;
        if ($row === null) {
            throw Problem::notFound('alert-not-found', 'No such alert on this number.');
        }
        $alerts->dismiss($row, self::userId($request));

        return response()->noContent();
    }

    /** Asks the provider now (once a minute per number at most). */
    public function refreshHealth(Request $request, string $number, NumberHealth $health): JsonResponse
    {
        $model = $this->find($number);
        $key = 'whatsapp-health-refresh:'.$model->id;
        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'The health was just refreshed. Try again in a minute.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
        if ($model->status === 'active' && ! $model->is_test) {
            $health->refresh($model); // asks the provider outside any transaction
        }

        return response()->json(['data' => $health->present($model->refresh(), self::userId($request))]);
    }

    /** A short test message to a phone (the seller's own): SendTestMessage. */
    public function testMessage(Request $request, string $number, SendTestMessage $test): JsonResponse
    {
        $model = $this->find($number);
        $data = $request->validate(['to' => ['required', 'string', 'max:32']]);

        return response()->json(['data' => $test->handle($model->id, $data['to'], $request, (string) $request->user()?->getAuthIdentifier())], 202);
    }

    /** The seller's own Meta app on a connected number: added, its token or secret replaced, or the number moved to it. */
    public function updateOwnApp(Request $request, string $number, OwnMetaApp $own, MetaApps $apps): JsonResponse
    {
        $model = $this->find($number);
        /** @var array{app_id?: string|null, app_secret?: string|null, access_token?: string|null, waba_id?: string|null, external_id?: string|null, pin?: string|null} $data */
        $data = $request->validate(self::ownAppRules('', 'nullable'));

        return $this->ownAppAnswer($own->change($model, $data, self::userId($request)), $apps);
    }

    /** A new verify token for the number's own Meta app, and its callback address set at Meta again. */
    public function renewOwnAppCallback(Request $request, string $number, OwnMetaApp $own, MetaApps $apps): JsonResponse
    {
        return $this->ownAppAnswer($own->renewCallback($this->find($number), self::userId($request)), $apps);
    }

    /**
     * Connects a number with credentials by hand: a 360dialog key, or a number on the seller's own Meta app (with
     * `credentials.app_id` and `app_secret`: OwnMetaApp). Without them a Meta number is on Trik's app, as before.
     */
    public function store(Request $request, ConnectNumber $connect, ProviderRegistry $providers, OwnMetaApp $own, MetaApps $apps, TenantContext $tenant): JsonResponse
    {
        if ($request->input('provider') === Provider::MetaCloud->value && ($request->filled('credentials.app_id') || $request->filled('credentials.app_secret'))) {
            if (! Features::enabled(OwnMetaApp::FEATURE, $tenant->require())) {
                throw Problem::notFound();
            }
            $data = $request->validate(['credentials' => ['required', 'array:app_id,app_secret,access_token,pin'],
                ...array_intersect_key(self::ownAppRules('', 'required'), ['waba_id' => 1, 'external_id' => 1]),
                ...array_diff_key(self::ownAppRules('credentials.', 'required'), ['credentials.waba_id' => 1, 'credentials.external_id' => 1])]);
            /** @var array{app_id: string, app_secret: string, access_token: string, pin?: string|null} $credentials */
            $credentials = $data['credentials'];

            return $this->ownAppAnswer($own->connect([...$credentials, 'waba_id' => (string) $data['waba_id'], 'external_id' => (string) $data['external_id']], self::userId($request)), $apps, 201);
        }

        $data = $request->validate([
            'provider' => ['required', Rule::in(array_map(fn (Provider $p) => $p->value, $providers->available()))],
            // ids end up in provider URLs: Meta ids are numeric, BSP channel ids are slugs
            'external_id' => ['required', 'string', $request->input('provider') === Provider::MetaCloud->value ? 'regex:/^\d{5,25}$/' : 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'waba_id' => [Rule::requiredIf($request->input('provider') === Provider::MetaCloud->value), 'nullable', 'string', 'regex:/^\d{5,25}$/'],
            'display_phone_number' => ['nullable', 'string', 'max:32'],
            'credentials' => ['required', 'array'],
            'credentials.api_key' => [Rule::requiredIf($request->input('provider') === Provider::Dialog360->value), 'string'],
            'credentials.access_token' => [Rule::requiredIf($request->input('provider') === Provider::MetaCloud->value), 'string'],
        ]);

        $provider = Provider::from($data['provider']);

        if (WhatsAppNumber::query()->where('provider', $provider)->where('external_id', $data['external_id'])->where('status', 'active')->exists()) {
            throw Problem::conflict('number-already-connected', 'This number is already connected.');
        }

        try {
            $number = $connect->handle(
                $provider,
                $data['external_id'],
                array_map('strval', array_intersect_key($data['credentials'], array_flip(['api_key', 'access_token']))),
                $data['waba_id'] ?? null,
                $data['display_phone_number'] ?? null,
            );
        } catch (ProviderRequestFailed $e) {
            throw Problem::unprocessable('provider-rejected', 'The provider rejected the connection: '.$e->getMessage(), ['provider_error' => $e->toArray()]);
        } catch (UniqueConstraintViolationException) {
            // connected in another workspace (invisible here): say so without saying where
            throw Problem::conflict('number-connected-elsewhere', 'This number is connected to another Trik workspace. Disconnect it there first.');
        }

        return response()->json(['data' => [...$number->toApi(), ...$apps->describe([$number])[$number->id]]], 201);
    }

    public function destroy(string $number, DisconnectNumber $disconnect): JsonResponse
    {
        return response()->json(['data' => $disconnect->handle($number)->toApi()]);
    }

    /**
     * Meta's ids are digits, its app secrets letters and digits, its tokens one printable word: anything else would end up
     * in an address or a header.
     *
     * @return array<string, list<string>>
     */
    private static function ownAppRules(string $prefix, string $needed): array
    {
        return [
            $prefix.'app_id' => [$needed, 'string', 'regex:/^\d{5,25}\z/'],
            $prefix.'app_secret' => [$needed, 'string', 'regex:/^[A-Za-z0-9]{16,128}\z/'],
            $prefix.'access_token' => [$needed, 'string', 'regex:/^[A-Za-z0-9._|~+\/=-]{16,2048}\z/'],
            $prefix.'pin' => ['nullable', 'string', 'regex:/^\d{6}\z/'],
            $prefix.'waba_id' => [$needed, 'string', 'regex:/^\d{5,25}\z/'],
            $prefix.'external_id' => [$needed, 'string', 'regex:/^\d{5,25}\z/'],
        ];
    }

    /** @param array{number: WhatsAppNumber, verify_token: string|null} $result */
    private function ownAppAnswer(array $result, MetaApps $apps, int $status = 200): JsonResponse
    {
        $number = $result['number'];

        // the verify token is for the seller's screen only, never a cache
        return response()->json(['data' => [...$number->toApi(), ...$apps->describe([$number])[$number->id], 'verify_token' => $result['verify_token']]], $status, ['Cache-Control' => 'no-store']);
    }

    private static function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    private function find(string $id): WhatsAppNumber
    {
        return (Str::isUuid($id) ? WhatsAppNumber::query()->find($id) : null) ?? throw Problem::notFound('number-not-found', 'No such number.');
    }

    /** @return list<string> none when the number's credentials can't be read (#362): the list still loads */
    private function capabilities(ProviderRegistry $providers, WhatsAppNumber $number): array
    {
        try {
            return array_map(fn ($c) => $c->value, $providers->for($number->toConnected())->capabilities());
        } catch (UnreadableSecret $e) {
            report($e);

            return [];
        }
    }
}
