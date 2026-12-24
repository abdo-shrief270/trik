<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Inbox\TeamDirectory;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\DisconnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\NumberAlerts;
use Modules\WhatsApp\Application\NumberHealth;
use Modules\WhatsApp\Application\NumberLimits;
use Modules\WhatsApp\Application\OnboardNumber;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Application\TemplateSendLimit;
use Modules\WhatsApp\Application\WebhookUrls;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\NumberAlert;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\AuditLog;
use Symfony\Component\HttpFoundation\Response;

final class NumberController
{
    public function index(Request $request, ProviderRegistry $providers, NumberLimits $limits, TenantContext $tenant): JsonResponse
    {
        $numbers = WhatsAppNumber::query()->orderBy('created_at')->orderBy('id')->get();
        // alerts of the last 7 days per number (#54) the caller hasn't dismissed, one query
        $alerts = NumberAlert::query()->where('created_at', '>', now()->subDays(7))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('whatsapp_number_alert_dismissals as d')
                ->whereColumn('d.alert_id', 'whatsapp_number_alerts.id')->where('d.user_id', self::userId($request)))
            ->selectRaw('number_id, count(*) as n')->groupBy('number_id')->pluck('n', 'number_id');

        return response()->json([
            'data' => $numbers->map(fn (WhatsAppNumber $n): array => [
                ...$n->toApi(),
                'capabilities' => $this->capabilities($providers, $n),
                'webhook_url' => WebhookUrls::forNumber($n->id, $n->provider),
                'recent_alerts' => (int) ($alerts[$n->id] ?? 0),
            ])->values(),
            // how many more numbers the workspace may connect (#267): its plan's numbers, or Trik's ceiling
            'meta' => ['limit' => $limits->usage($tenant->require())],
        ]);
    }

    /** Label, colour and default team (#267). Only the fields sent change. */
    public function update(Request $request, string $number, TeamDirectory $teams, AuditLog $audit): JsonResponse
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

        return response()->json(['data' => [...$model->toApi(), 'webhook_url' => WebhookUrls::forNumber($model->id, $model->provider)]]);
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

    /**
     * Sends a short test message to a phone (the seller's own), to check the number sends and its webhook answers (#48):
     * the first delivery back marks the webhook verified. The Fake and test numbers simulate that delivery.
     */
    public function testMessage(Request $request, string $number, SendMessage $send, OnboardNumber $onboard, TemplateSendLimit $limit): JsonResponse
    {
        $model = $this->find($number);
        $data = $request->validate(['to' => ['required', 'string', 'max:32']]);
        try {
            $to = PhoneNumber::fromString($data['to']);
        } catch (InvalidArgumentException) {
            throw Problem::invalid(['to' => ['Not a phone number.']]);
        }
        $limit->hit($request);
        $message = $send->handle($model, $to, new TextMessage('Trik ✓ WhatsApp is connected. · رقم WhatsApp متوصل بـ Trik.'), sentBy: (string) $request->user()?->getAuthIdentifier());
        if (in_array($model->provider, [Provider::Fake, Provider::Lab], true)) {
            $onboard->simulateWebhook($model);
        }

        return response()->json(['data' => ['message_id' => $message->id, 'status' => $message->status->value, 'test' => (bool) $model->is_test]], 202);
    }

    /**
     * Pilot onboarding: connect a number with credentials from the provider's onboarding.
     * (The in-app embedded onboarding flow replaces this for self-serve sellers.)
     */
    public function store(Request $request, ConnectNumber $connect, ProviderRegistry $providers): JsonResponse
    {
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

        return response()->json(['data' => [...$number->toApi(), 'webhook_url' => WebhookUrls::forNumber($number->id, $provider)]], 201);
    }

    public function destroy(string $number, DisconnectNumber $disconnect): JsonResponse
    {
        return response()->json(['data' => $disconnect->handle($number)->toApi()]);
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
