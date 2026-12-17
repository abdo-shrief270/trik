<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\PublicApi;

use App\Support\Developer\PublicInput;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * The message templates of a number (#284, `templates:read`): the default number's unless `number_id` names another.
 * Read from the provider (and cached for sends), like Settings › Templates. `status=approved` keeps only those a
 * send can use.
 */
final class PublicTemplatesController
{
    public function index(Request $request, NumberDirectory $numbers, NumberTemplates $templates): JsonResponse
    {
        $in = PublicInput::query($request, ['number_id' => ['sometimes', 'uuid'], 'status' => ['sometimes', 'in:approved'], 'category' => ['sometimes', 'in:marketing,utility,authentication']]);
        $id = $in['number_id'] ?? $numbers->defaultNumberId() ?? throw Problem::conflict('no-number', 'Connect a WhatsApp number first.');
        $number = WhatsAppNumber::query()->whereKey($id)->first() ?? throw Problem::notFound();
        try {
            $list = $templates->fresh($number);
        } catch (ProviderRequestFailed $e) {
            throw $e->retryable ? NumberTemplates::unavailable() : $e;
        }
        $list = array_values(array_filter($list, fn (Template $t): bool => (! isset($in['status']) || strtoupper($t->status) === 'APPROVED')
            && (! isset($in['category']) || strtolower($t->category) === $in['category'])));

        return response()->json(['data' => array_map(fn (Template $t): array => [
            'name' => $t->name, 'language' => $t->language, 'status' => strtolower($t->status), 'category' => strtolower($t->category), 'components' => $t->components,
        ], $list), 'meta' => ['number_id' => $number->id]]);
    }
}
