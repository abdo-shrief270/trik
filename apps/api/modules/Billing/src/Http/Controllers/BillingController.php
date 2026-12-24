<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Billing\Application\BillingCurrencies;
use Modules\Billing\Application\ChangePlan;
use Modules\Billing\Application\Credits;
use Modules\Billing\Application\DataExports;
use Modules\Billing\Application\InvoiceHtml;
use Modules\Billing\Application\Invoices;
use Modules\Billing\Application\Payments;
use Modules\Billing\Application\Plans;
use Modules\Billing\Application\Subscriptions;
use Modules\Billing\Application\UsageMeter;
use Modules\Billing\Application\Vat;
use Modules\Billing\Domain\ExportStatus;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Gateways\FakeGateway;
use Modules\Billing\Infrastructure\Models\DataExport;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\Payment;
use Modules\Billing\Infrastructure\Models\PaymentMethod;
use Modules\Workspaces\Application\WorkspaceLocale;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The seller's billing (#147–#153, #149, #292): everything inside the workspace (X-Workspace-Id). */
final class BillingController
{
    /**
     * The public catalogue (#147): the plans sold in a currency, priced in it. `?currency=` (EGP, SAR, AED or USD) wins;
     * without it, the visitor's country as Cloudflare's edge reports it (`CF-IPCountry`, owner decision 2026-12-21) picks
     * that country's billing currency when plans are priced in it, else EGP. An unknown currency is 422; a currency
     * nothing is sold in yet is an empty list. A list chosen by the visitor's country varies with that header and is
     * only cached by the browser (`private`, `Vary: CF-IPCountry`): a shared cache must never give a Saudi visitor's
     * prices to an Egyptian one. Asked for by currency it is `public`, except on a call from the seller app's origin,
     * which carries the session and XSRF cookies (`private`).
     */
    public function plans(Request $request, Plans $plans): JsonResponse
    {
        $data = $request->validate(['currency' => ['sometimes', 'string', Rule::in(Plans::CURRENCIES)]]);
        $header = self::countryHeader();
        $country = isset($data['currency']) ? null : self::visitorCountry($request, $header);
        [$currency, $source] = match (true) {
            isset($data['currency']) => [(string) $data['currency'], 'query'],
            $country !== null => [$plans->visitorCurrency($country), 'country'],
            default => ['EGP', 'default'],
        };
        $vat = Vat::rate($currency);

        $response = response()->json(['data' => array_map(fn ($p): array => $plans->present($p), $plans->offered($currency)), 'meta' => [
            'currency' => $currency,
            // where the currency came from: the query, the visitor's country (and which), or the default
            'currency_source' => $source,
            'country' => $country,
            'currencies' => Plans::CURRENCIES,
            'trial' => ['days' => (int) config('billing.trial.days', 14), 'plan' => $plans->trialPlan(), 'included_orders' => (int) config('billing.trial.included_orders', 0)],
            // the VAT added to these prices: Egyptian VAT on EGP when it is on, none on the Gulf and USD prices
            'vat' => ['enabled' => $vat > 0, 'rate_basis_points' => $vat],
        ]]);
        // a shared cache may keep only a list that is the same for everyone: asked for by currency, and without the
        // session and XSRF cookies a call from the seller app's own origin gets (Sanctum's stateful requests)
        if (isset($data['currency']) && ! $request->hasSession()) {
            return $response->header('Cache-Control', 'public, max-age=300');
        }
        if (isset($data['currency'])) {
            return $response->header('Cache-Control', 'private, max-age=300');
        }
        $response->header('Cache-Control', 'private, max-age=300');

        return $header !== null ? $response->setVary($header, false) : $response;
    }

    /** The header the edge puts the visitor's country in (`billing.visitor_country_header`, CF-IPCountry); null: not used. */
    private static function countryHeader(): ?string
    {
        $header = trim((string) config('billing.visitor_country_header', ''));

        return preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/', $header) === 1 ? $header : null;
    }

    /**
     * The visitor's country from the edge: two letters (ISO 3166-1 alpha-2), upper-cased. Cloudflare sets the header
     * itself (a client's own value is replaced) and the origin only accepts Cloudflare (CLAUDE.md, the edge runbook);
     * it only ever chooses which public prices are shown. `XX` (unknown), `T1` (Tor) and anything else: null.
     */
    private static function visitorCountry(Request $request, ?string $header): ?string
    {
        $value = $header !== null ? strtoupper(trim((string) $request->headers->get($header, ''))) : '';

        return preg_match('/^[A-Z]{2}$/', $value) === 1 && $value !== 'XX' ? $value : null;
    }

    public function subscription(Subscriptions $subscriptions, Credits $credits, Invoices $invoices): JsonResponse
    {
        return response()->json(['data' => $subscriptions->present($subscriptions->ensure(), $credits, $invoices)]);
    }

    public function choose(Request $request, ChangePlan $change, Subscriptions $subscriptions, Credits $credits, Invoices $invoices, Plans $plans): JsonResponse
    {
        $data = $request->validate([
            // offered in the workspace's billing currency: ChangePlan refuses the rest (422)
            'plan' => ['required', 'string', 'max:32'],
            'interval' => ['sometimes', Rule::enum(Interval::class)],
            'coupon' => ['sometimes', 'nullable', 'string', 'max:40'],
            'start_now' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $result = $change->choose((string) $data['plan'], Interval::from((string) ($data['interval'] ?? 'month')), isset($data['coupon']) ? (string) $data['coupon'] : null,
            (bool) ($data['start_now'] ?? false), (string) $user?->getAuthIdentifier(), $user?->email);

        return response()->json(['data' => [
            'subscription' => $subscriptions->present($subscriptions->ensure(), $credits, $invoices),
            'invoice' => $result['invoice'] !== null ? $invoices->present($result['invoice']->refresh()) : null,
            'checkout' => $result['checkout'],
            'charging' => $result['charging'],
        ]]);
    }

    public function cancel(Request $request, ChangePlan $change, Subscriptions $subscriptions, Credits $credits, Invoices $invoices): JsonResponse
    {
        $change->cancel((string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $subscriptions->present($subscriptions->ensure(), $credits, $invoices)]);
    }

    public function resume(Request $request, ChangePlan $change, Subscriptions $subscriptions, Credits $credits, Invoices $invoices): JsonResponse
    {
        $change->resume((string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $subscriptions->present($subscriptions->ensure(), $credits, $invoices)]);
    }

    /** The plans this workspace can choose: those sold in its billing currency (#147), priced in it. */
    public function offer(Plans $plans, Subscriptions $subscriptions, BillingCurrencies $currencies): JsonResponse
    {
        $sub = $subscriptions->ensure();
        // once, from the row in hand (#591 follow-up)
        $billing = $currencies->describeSubscription($sub)['currency'];
        $currency = ChangePlan::paidTermRunning($sub) ? Plans::subscriptionCurrency($sub) : $billing;

        return response()->json(['data' => array_map(fn ($p): array => $plans->present($p), $plans->offered($currency)), 'meta' => [
            'currency' => $currency,
            'workspace_billing_currency' => $billing,
        ]]);
    }

    /**
     * What happens past the bundle (#147): `allow` (billed per extra order), `cap` with `cap` (at most that many extra
     * orders billed a period, then new confirmations stop), `block` (new confirmations stop at the bundle).
     */
    public function overage(Request $request, ChangePlan $change, Subscriptions $subscriptions, Credits $credits, Invoices $invoices): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['allow', 'cap', 'block'])],
            'cap' => ['required_if:mode,cap', 'nullable', 'integer:strict', 'min:0', 'max:10000000'],
        ]);
        $change->setOverage((string) $data['mode'], $data['mode'] === 'cap' ? (int) $data['cap'] : null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $subscriptions->present($subscriptions->ensure(), $credits, $invoices)]);
    }

    public function usage(Subscriptions $subscriptions, UsageMeter $meter, Plans $plans, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        $sub = $subscriptions->ensure();
        $from = CarbonImmutable::parse($sub->period_start);
        $to = CarbonImmutable::parse($sub->period_end);
        $now = CarbonImmutable::now();
        $plan = $plans->forSubscription($sub);
        $trial = $sub->status === SubscriptionStatus::Trialing;
        $included = $trial ? $sub->trial_included_orders : $plan->includedOrders;
        $used = $meter->count($from, $to);
        // the orders whose confirmation the overage setting held back: counted, never billed (#591 follow-up)
        $billable = $meter->billable($from, $to);
        $total = max(1, (int) $from->diffInSeconds($to, true));
        $elapsed = max(3600, (int) $from->diffInSeconds(min($now, $to), true));
        $forecast = $now->greaterThanOrEqualTo($to) ? $used : intdiv($used * $total, min($total, $elapsed));
        $cap = Subscriptions::overageCap($sub);
        $carry = Subscriptions::overageCarry($sub);
        $over = $trial ? 0 : Invoices::billableOverage($billable, $included, $cap, $carry);
        $forecastOver = $trial ? 0 : Invoices::billableOverage($forecast - ($used - $billable), $included, $cap, $carry);

        return response()->json(['data' => [
            'period' => ['start' => $from->toIso8601String(), 'end' => $to->toIso8601String()],
            'trial' => $trial,
            'included' => $included,
            'used' => $used,
            'remaining' => max(0, $included - $used),
            'forecast' => $forecast,
            'overage_orders' => $over,
            'overage_price' => $trial ? 0 : $plan->overagePrice,
            'overage_amount' => $over * ($trial ? 0 : $plan->overagePrice),
            'forecast_overage_amount' => $forecastOver * ($trial ? 0 : $plan->overagePrice),
            'overage' => ['mode' => $sub->overage_mode, 'cap' => $sub->overage_cap,
                // new orders are not sent for confirmation (block, or cap reached); the trial never stops them
                'confirmations_stopped' => ! $trial && Invoices::overageReached($billable, $included, $cap, $carry),
                // orders this period whose confirmation the setting held back (not billed)
                'held_back' => $used - $billable],
            'currency' => $plan->currency,
            'timezone' => $locale->timezone($tenant->require()),
            'by_day' => $meter->byDay($from, $to, $locale->timezone($tenant->require()), $now),
        ]]);
    }

    public function invoices(Request $request, Invoices $invoices): JsonResponse
    {
        $page = Invoice::query()->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        return CursorPage::response($page, fn (Invoice $i): array => $invoices->present($i));
    }

    public function invoice(string $invoice, Invoices $invoices): JsonResponse
    {
        return response()->json(['data' => $invoices->present(self::findInvoice($invoice))]);
    }

    public function invoiceHtml(string $invoice, Invoices $invoices, InvoiceHtml $html, TenantContext $tenant): Response
    {
        $found = self::findInvoice($invoice);
        $name = (string) Catalog::table('workspaces')->where('id', $tenant->require())->value('name');

        return self::html($html->render($invoices->present($found), $name));
    }

    public function pay(Request $request, string $invoice, Payments $payments): JsonResponse
    {
        $found = self::findInvoice($invoice);
        $user = $request->user();

        return response()->json(['data' => $payments->checkout($found, $user?->email)]);
    }

    public function paymentMethods(): JsonResponse
    {
        return response()->json(['data' => PaymentMethod::query()->orderByDesc('is_default')->orderByDesc('created_at')->get()
            ->map(fn (PaymentMethod $m): array => ['id' => $m->id, 'gateway' => $m->gateway, 'brand' => $m->brand, 'last4' => $m->last4,
                'expires' => $m->expires, 'is_default' => $m->is_default, 'created_at' => $m->created_at?->toIso8601String()])->values()->all()]);
    }

    public function removePaymentMethod(string $method): Response
    {
        $found = Str::isUuid($method) ? PaymentMethod::query()->find($method) : null;
        if ($found === null) {
            throw Problem::notFound();
        }
        $found->delete();

        return response()->noContent();
    }

    /**
     * One payment as the gateway's signed event left it: the page a checkout returns to asks this, and never believes its
     * own address. `pending` until the gateway says (ask again); never the checkout address or the gateway's reference.
     */
    public function payment(string $payment): JsonResponse
    {
        $found = Payment::query()->find($payment) ?? throw Problem::notFound();
        $invoice = Invoice::query()->find($found->invoice_id);

        return response()->json(['data' => [
            'id' => $found->id, 'status' => $found->status->value, 'method' => $found->method, 'amount' => $found->amount, 'currency' => $found->currency,
            'invoice_id' => $found->invoice_id, 'invoice_status' => $invoice?->status->value, 'failure_code' => $found->failure_code,
            'created_at' => $found->created_at?->toIso8601String(), 'completed_at' => $found->completed_at?->toIso8601String(),
        ]])->header('Cache-Control', 'no-store');
    }

    /** The fake gateway's checkout page calls this (local, tests and demos; 404 in production and for other gateways). */
    public function fakeComplete(Request $request, string $payment, Payments $payments): JsonResponse
    {
        $data = $request->validate(['outcome' => ['required', Rule::in(['paid', 'failed'])], 'save_method' => ['sometimes', 'boolean']]);
        $found = Str::isUuid($payment) ? Payment::query()->find($payment) : null;
        if ($found === null || $found->gateway !== 'fake' || ! FakeGateway::usable()) {
            throw Problem::notFound();
        }
        $payments->fromEvent(FakeGateway::event($found->id, $data['outcome'] === 'paid', (bool) ($data['save_method'] ?? false)));
        $found->refresh();

        return response()->json(['data' => ['payment_id' => $found->id, 'status' => $found->status->value, 'invoice_id' => $found->invoice_id]]);
    }

    public function requestExport(Request $request, DataExports $exports): JsonResponse
    {
        return response()->json(['data' => $exports->present($exports->request((string) $request->user()?->getAuthIdentifier()))], 202);
    }

    public function exports(DataExports $exports): JsonResponse
    {
        return response()->json(['data' => DataExport::query()->orderByDesc('created_at')->limit(20)->get()
            ->map(fn (DataExport $e): array => $exports->present($e))->values()->all()]);
    }

    public function download(string $export): StreamedResponse
    {
        $found = Str::isUuid($export) ? DataExport::query()->find($export) : null;
        if ($found === null) {
            throw Problem::notFound();
        }
        if ($found->status !== ExportStatus::Ready || $found->path === null || ($found->expires_at !== null && $found->expires_at->isPast())) {
            throw Problem::make(410, 'export-unavailable', 'This export is not ready or has expired.');
        }

        return Storage::disk($found->disk)->download($found->path, 'trik-export-'.$found->created_at?->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip']);
    }

    public static function findInvoice(string $id): Invoice
    {
        return (Str::isUuid($id) ? Invoice::query()->find($id) : null) ?? throw Problem::notFound();
    }

    public static function html(string $body): Response
    {
        return response($body, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
