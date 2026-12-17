<?php

declare(strict_types=1);

namespace Modules\Developer\Http\Controllers;

use App\Support\Developer\ApiCaller;
use App\Support\Http\KeyIdempotency;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Developer\Application\ApiMessaging;
use Modules\Developer\Application\OneTimeCodes;
use Modules\Developer\Application\Webhooks;
use Modules\Developer\Domain\EventType;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;

/**
 * The developer platform's own public endpoints (#284, #146, #287, #208), with a developer key (AuthenticateApiKey runs
 * the request inside the key's workspace): who am I, REST hooks for Zapier/Make/n8n, sending messages, one-time codes,
 * and the public API's OpenAPI document. Writes that send take `Idempotency-Key` (KeyIdempotency, per workspace and
 * key mode). Unknown fields are refused.
 */
final class PublicController
{
    public function __construct(private readonly KeyIdempotency $idempotency) {}

    /** Zapier's "test the connection": the key's workspace, mode and scopes. */
    public function me(Request $request): JsonResponse
    {
        $caller = self::caller($request);

        return response()->json(['data' => [
            'workspace' => ['id' => $caller->workspaceId, 'name' => (string) Catalog::table('workspaces')->where('id', $caller->workspaceId)->value('name')],
            'key' => ['prefix' => $caller->keyPrefix, 'mode' => $caller->sandbox ? 'test' : 'live', 'scopes' => $caller->scopes],
        ]]);
    }

    /** The REST hooks this key subscribed. */
    public function hooks(Request $request): JsonResponse
    {
        $caller = self::caller($request);

        return response()->json(['data' => WebhookSubscription::query()->where('key_id', $caller->keyId)->where('source', 'hook')->orderBy('created_at')->get()
            ->map(fn (WebhookSubscription $s): array => self::hook($s))->values()]);
    }

    /**
     * Zapier's REST Hook subscribe (`target_url` + `event`; `events` for several): 201 with the id to unsubscribe
     * with and the signing secret. The key must be able to read what the event carries (orders:read for order.*…).
     */
    public function subscribe(Request $request, Webhooks $webhooks): JsonResponse
    {
        $caller = self::caller($request);
        $data = self::validate($request->all(), [
            'target_url' => ['required', 'string', 'max:2048', 'url:https'],
            'event' => ['required_without:events', 'string', 'max:40'],
            'events' => ['required_without:event', 'array', 'min:1', 'max:'.count(EventType::ALL)], 'events.*' => ['string', 'max:40'],
            'description' => ['sometimes', 'nullable', 'string', 'max:120'],
        ], ['target_url', 'event', 'events', 'description']);
        $events = Webhooks::events(isset($data['events']) ? array_values($data['events']) : [(string) $data['event']]);
        foreach ($events as $event) {
            $scope = EventType::scopeFor($event);
            if (! $caller->can($scope)) {
                throw Problem::make(403, 'insufficient-scope', "Subscribing to {$event} needs the {$scope} scope.", ['scope' => $scope]);
            }
        }
        [$sub, $secret] = $webhooks->create($caller->workspaceId, (string) $data['target_url'], $events, $data['description'] ?? 'REST hook', 'hook', $caller->keyId, null);

        return response()->json(['data' => [...self::hook($sub), 'secret' => $secret]], 201);
    }

    /** Zapier's REST Hook unsubscribe. Only this key's hooks; another's (or another workspace's) is a 404. */
    public function unsubscribe(Request $request, string $hook, Webhooks $webhooks): Response
    {
        $caller = self::caller($request);
        $sub = (Str::isUuid($hook) ? WebhookSubscription::query()->where('key_id', $caller->keyId)->where('source', 'hook')->find($hook) : null) ?? throw Problem::notFound();
        $webhooks->delete($sub, null);

        return response()->noContent();
    }

    public function sendMessage(Request $request, ApiMessaging $messaging): JsonResponse
    {
        $caller = self::caller($request);

        return $this->idempotency->run($request, 'developer:idem:', $caller->workspaceId.'|'.($caller->sandbox ? 'test' : 'live'), 'public-api', function () use ($request, $messaging, $caller): JsonResponse {
            /** @var array{to: string, number_id?: string|null, type: string, text?: array{body: string}, purpose?: string, template?: array{name: string, language: string, params?: list<string>, components?: list<array<string, mixed>>}} $data */
            $data = self::validate($request->all(), [
                'to' => ['required', 'string', 'max:32'],
                'number_id' => ['sometimes', 'nullable', 'uuid'],
                'type' => ['required', 'in:text,template'],
                'text' => ['required_if:type,text', 'prohibited_unless:type,text', 'array:body'], 'text.body' => ['required_with:text', 'string', 'min:1', 'max:4096'],
                'purpose' => ['sometimes', 'in:utility,marketing'],
                'template' => ['required_if:type,template', 'prohibited_unless:type,template', 'array:name,language,params,components'],
                'template.name' => ['required_with:template', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
                'template.language' => ['required_with:template', 'string', 'max:15', 'regex:/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/'],
                'template.params' => ['sometimes', 'array', 'max:20', 'prohibits:template.components'], 'template.params.*' => ['string', 'max:1024'],
                'template.components' => ['sometimes', 'array', 'max:10'], 'template.components.*' => ['array'],
            ], ['to', 'number_id', 'type', 'text', 'purpose', 'template']);

            return response()->json(['data' => $messaging->send($data, $caller)], 202);
        });
    }

    public function sendCode(Request $request, OneTimeCodes $codes): JsonResponse
    {
        $caller = self::caller($request);

        return $this->idempotency->run($request, 'developer:idem:', $caller->workspaceId.'|'.($caller->sandbox ? 'test' : 'live'), 'public-api', function () use ($request, $codes, $caller): JsonResponse {
            /** @var array{to: string, channel?: string, language?: string, sms_fallback?: bool, number_id?: string|null, template?: array{name: string, language: string}|null} $data */
            $data = self::validate($request->all(), [
                'to' => ['required', 'string', 'max:32'],
                'channel' => ['sometimes', 'in:whatsapp,sms'],
                'language' => ['sometimes', 'in:ar,en'],
                'sms_fallback' => ['sometimes', 'boolean'],
                'number_id' => ['sometimes', 'nullable', 'uuid'],
                'template' => ['sometimes', 'nullable', 'array:name,language'],
                'template.name' => ['required_with:template', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
                'template.language' => ['required_with:template', 'string', 'max:15', 'regex:/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/'],
            ], ['to', 'channel', 'language', 'sms_fallback', 'number_id', 'template']);

            return response()->json(['data' => $codes->send($data, $caller)], 202);
        }, 'Send an Idempotency-Key header, the same on retries of one code (a retry must not send a second code).');
    }

    public function verifyCode(Request $request, string $code, OneTimeCodes $codes): JsonResponse
    {
        $data = self::validate($request->all(), ['code' => ['required', 'string', 'max:10']], ['code']);

        return response()->json(['data' => $codes->verify($code, (string) $data['code'], self::caller($request))]);
    }

    /** The public API's OpenAPI document (#288), generated from the contract (scripts/developer/public-api.py). */
    public function openapi(): Response
    {
        $file = base_path('resources/openapi/public.v1.json');
        if (! is_file($file)) {
            throw Problem::notFound();
        }

        return response((string) file_get_contents($file), 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=3600', 'Access-Control-Allow-Origin' => '*']);
    }

    /** @return array<string, mixed> */
    private static function hook(WebhookSubscription $s): array
    {
        return ['id' => $s->id, 'target_url' => $s->url, 'events' => array_values($s->events), 'active' => $s->active, 'created_at' => $s->created_at->toIso8601String()];
    }

    private static function caller(Request $request): ApiCaller
    {
        return ApiCaller::of($request) ?? throw Problem::make(401, 'invalid-api-key', 'Send a valid API key.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $allowed  top-level fields; anything else is refused
     * @return array<string, mixed>
     */
    private static function validate(array $input, array $rules, array $allowed): array
    {
        $unknown = array_values(array_diff(array_keys($input), $allowed));
        if ($unknown !== []) {
            throw Problem::unprocessable('unknown-fields', 'Unknown fields: '.implode(', ', $unknown).'.', ['fields' => $unknown]);
        }

        return Validator::make($input, $rules)->validate();
    }
}
