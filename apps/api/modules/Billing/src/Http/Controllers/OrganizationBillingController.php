<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Modules\Billing\Application\BillingContacts;
use Modules\Billing\Application\InvoiceHtml;
use Modules\Billing\Application\Invoices;
use Modules\Billing\Application\OrganizationBilling;
use Modules\Workspaces\Application\ActiveOrganization;

/** The organization's billing (#371): X-Organization-Id, `organization.billing.manage` (owners and the billing role). */
final class OrganizationBillingController
{
    public function show(ActiveOrganization $active, OrganizationBilling $billing, BillingContacts $contacts): JsonResponse
    {
        return response()->json(['data' => [
            'workspaces' => $billing->summary($active->id()),
            'contact' => $contacts->forOrganization($active->id()),
        ]]);
    }

    public function invoices(Request $request, ActiveOrganization $active, OrganizationBilling $billing): JsonResponse
    {
        $data = $request->validate(['before' => ['sometimes', 'uuid'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $limit = (int) ($data['per_page'] ?? 50);
        $items = $billing->invoices($active->id(), isset($data['before']) ? (string) $data['before'] : null, $limit);

        return response()->json(['data' => $items, 'meta' => ['next_before' => count($items) === $limit ? $items[$limit - 1]['id'] : null]]);
    }

    public function invoiceHtml(string $invoice, ActiveOrganization $active, OrganizationBilling $billing, Invoices $invoices, InvoiceHtml $html): Response
    {
        $found = Str::isUuid($invoice) ? $billing->invoice($active->id(), $invoice) : null;
        if ($found === null) {
            throw Problem::notFound();
        }

        return BillingController::html($html->render($invoices->present($found), $billing->workspaces($active->id())[$found->workspace_id] ?? ''));
    }

    public function contact(ActiveOrganization $active, BillingContacts $contacts): JsonResponse
    {
        return response()->json(['data' => $contacts->forOrganization($active->id())]);
    }

    public function updateContact(Request $request, ActiveOrganization $active, BillingContacts $contacts): JsonResponse
    {
        /** @var array{email: string, company_name?: string|null, tax_id?: string|null, address?: string|null} $data */
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'company_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-\/ ]+$/'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $contacts->update($active->id(), $data, (string) $request->user()?->getAuthIdentifier())]);
    }
}
