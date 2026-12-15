<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\TemplateManager;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\ManagedTemplate;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

final class TemplateController
{
    /**
     * Always the provider's list now (Settings shows approvals as they land); it also refreshes the send check's cache.
     * A provider that is down, throttling or too slow (NumberTemplates::LIST_BUDGET_SECONDS) answers 503.
     */
    public function index(string $number, ProviderRegistry $providers, NumberTemplates $cache): JsonResponse
    {
        $model = WhatsAppNumber::query()->findOrFail($number);
        $this->provider($model, $providers);

        try {
            $templates = $cache->fresh($model);
        } catch (ProviderRequestFailed $e) {
            throw $e->retryable ? NumberTemplates::unavailable() : $e;
        }

        return response()->json(['data' => array_map(fn (Template $t): array => (array) $t, $templates)]);
    }

    public function store(Request $request, string $number, ProviderRegistry $providers, NumberTemplates $cache, TemplateManager $manager): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:'.OutgoingMessages::TEMPLATE_NAME],
            'language' => ['required', 'string', 'max:15'],
            'category' => ['required', 'in:marketing,utility,authentication,MARKETING,UTILITY,AUTHENTICATION'],
            'components' => ['required', 'array', 'min:1'],
            'components.*' => ['array'],
        ]);

        $model = WhatsAppNumber::query()->findOrFail($number);
        $id = $this->provider($model, $providers)->createTemplate(
            $data['name'],
            $data['language'],
            strtoupper($data['category']),
            array_values($data['components']),
        );
        $cache->forget($model);
        // tracked by the template manager too (#52): its status follows the provider's webhooks
        $manager->track($model, $data['name'], $data['language'], $data['category'], array_values($data['components']), $id, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => ['id' => $id, 'name' => $data['name'], 'status' => 'pending']], 201);
    }

    public function destroy(string $number, string $name, ProviderRegistry $providers, NumberTemplates $cache): JsonResponse
    {
        $model = WhatsAppNumber::query()->findOrFail($number);
        $this->provider($model, $providers)->deleteTemplate($name);
        $cache->forget($model);
        ManagedTemplate::query()->where('number_id', $model->id)->where('name', $name)->whereNotNull('provider_template_id')->delete();

        return response()->json(null, 204);
    }

    private function provider(WhatsAppNumber $number, ProviderRegistry $providers): WhatsAppProvider
    {
        $adapter = $providers->for($number->toConnected());

        if (! $adapter->supports(Capability::Templates)) {
            throw Problem::unprocessable('capability-unsupported', 'This number\'s provider does not manage templates.');
        }

        return $adapter;
    }
}
