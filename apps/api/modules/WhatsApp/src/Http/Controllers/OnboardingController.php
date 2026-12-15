<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\WhatsApp\Application\OnboardNumber;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\WebhookUrls;
use Modules\WhatsApp\Domain\Provider;

/** In-app "Connect WhatsApp" (#48, #330): start, read, complete. Behind the `whatsapp_onboarding` feature. */
final class OnboardingController
{
    public function store(Request $request, OnboardNumber $onboard, ProviderRegistry $providers): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['sometimes', 'string', Rule::in(array_map(fn (Provider $p): string => $p->value, $providers->available()))],
        ]);
        $started = $onboard->start(isset($data['provider']) ? Provider::from($data['provider']) : null, $this->actor($request));

        return response()->json(['data' => [
            ...$started['onboarding']->toApi(),
            // shown once: the browser hands it back on completion (only its hash is kept)
            'state' => $started['state'],
            'launch' => $started['launch']->toArray(),
        ]], 201);
    }

    public function show(string $onboarding, OnboardNumber $onboard): JsonResponse
    {
        return response()->json(['data' => $onboard->find($onboarding)->toApi()]);
    }

    public function complete(Request $request, string $onboarding, OnboardNumber $onboard): JsonResponse
    {
        $session = $onboard->find($onboarding);
        $base = $request->validate([
            'state' => ['required', 'string', 'max:255'],
            'error' => ['sometimes', 'string', 'in:cancelled'],
        ]);
        // the state first: a forged or replayed request from elsewhere changes nothing
        $onboard->checkState($session, $base['state'], $this->actor($request));
        $input = isset($base['error']) ? [] : $request->validate($onboard->rules($session));

        $result = $onboard->complete($session, $input, $base['error'] ?? null, $this->actor($request));
        $number = $result['number'];

        return response()->json(['data' => [
            'onboarding' => $session->refresh()->toApi(),
            'number' => [...$number->toApi(), 'webhook_url' => WebhookUrls::forNumber($number->id, $number->provider)],
        ]], $result['created'] ? 201 : 200);
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
