<?php

declare(strict_types=1);

namespace Modules\Payments\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Http\JsonResponse;
use Modules\Payments\Application\PaymentPage;
use Modules\Payments\Infrastructure\AccountRouter;

/**
 * The customer's payment page data (A14, C2, C3), for whoever holds the link's token: no session. Unknown, malformed,
 * switched off (`payment_links` and `deposit_links` both off) or suspended answers the same 404. Rate limited
 * (route: `customer-link`). Never cached by a shared cache: the state changes when the customer pays.
 */
final class PaymentPageController
{
    public function show(string $token, AccountRouter $router, TenantContext $tenant, PaymentPage $page): JsonResponse
    {
        $ws = preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1 ? $router->workspaceOfToken(hash('sha256', $token)) : null;
        if ($ws === null || WorkspaceStatus::suspended($ws) || (! Features::enabled('payment_links', $ws) && ! Features::enabled('deposit_links', $ws))) {
            throw Problem::notFound();
        }
        $store = (string) Catalog::table('workspaces')->where('id', $ws)->value('name');
        $data = $tenant->run($ws, fn (): ?array => $page->present($token, $store));
        if ($data === null) {
            throw Problem::notFound();
        }

        return response()->json(['data' => $data])->withHeaders(['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex', 'Referrer-Policy' => 'no-referrer']);
    }
}
