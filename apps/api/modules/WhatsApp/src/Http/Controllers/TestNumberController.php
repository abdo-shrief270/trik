<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\WhatsApp\Application\TestNumbers;
use Modules\WhatsApp\Application\WebhookUrls;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\AuditLog;

/** The workspace's test number (#268): never calls WhatsApp. */
final class TestNumberController
{
    public function store(Request $request, TestNumbers $tests, AuditLog $audit, TenantContext $tenant): JsonResponse
    {
        $result = $tests->ensure();
        $number = $result['number'];
        if ($result['created']) {
            $audit->workspace($tenant->require(), 'whatsapp.test_number_created', (string) $request->user()?->getAuthIdentifier(), null, ['number_id' => $number->id]);
        }

        return response()->json(['data' => [...$number->toApi(), 'webhook_url' => WebhookUrls::forNumber($number->id, $number->provider)]], $result['created'] ? 201 : 200);
    }

    /** "A customer writes to the test number": through the real webhook intake, so flows run as they would. */
    public function inbound(Request $request, TestNumbers $tests): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'string', 'max:32'],
            'text' => ['required', 'string', 'max:4096'],
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $number = $tests->find() ?? throw Problem::notFound('test-number-not-found', 'Create the test number first.');
        try {
            $from = PhoneNumber::fromString($data['from']);
        } catch (InvalidArgumentException) {
            throw Problem::invalid(['from' => ['Not a phone number.']]);
        }

        return response()->json(['data' => [
            'number_id' => $number->id,
            'message_id' => $tests->inbound($number, $from, $data['text'], $data['name'] ?? null),
            'test' => true,
        ]], 202);
    }
}
