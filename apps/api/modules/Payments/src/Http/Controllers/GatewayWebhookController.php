<?php

declare(strict_types=1);

namespace Modules\Payments\Http\Controllers;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payments\Application\Contracts\InvalidGatewayWebhook;
use Modules\Payments\Application\PaymentGateways;
use Modules\Payments\Application\PaymentLinks;
use Modules\Payments\Infrastructure\AccountRouter;
use Modules\Payments\Infrastructure\Models\Account;

/**
 * A gateway's webhook to one seller account (#205): `/webhooks/payments/{gateway}/{account}`. The account (found with
 * payments_account_route(), ids only) gives the workspace and the secret the webhook is checked with; the event then
 * only reaches that account's links. 404 for an unknown or disconnected account, 401 for a bad signature.
 */
final class GatewayWebhookController
{
    public function __invoke(Request $request, string $gateway, string $account, PaymentGateways $gateways, AccountRouter $router, TenantContext $tenant, PaymentLinks $links): JsonResponse
    {
        $workspaceId = $router->workspaceOf($account) ?? throw Problem::notFound('unknown-account', 'Unknown payment account.');
        // the same answer as an unknown account: a wrong gateway in the path never confirms that an account exists
        $impl = $gateways->forWorkspace($workspaceId, $gateway) ?? throw Problem::notFound('unknown-account', 'Unknown payment account.');

        return $tenant->run($workspaceId, function () use ($request, $impl, $account, $links): JsonResponse {
            $model = Account::query()->whereKey($account)->where('provider', $impl->key())->where('status', 'active')->first()
                ?? throw Problem::notFound('unknown-account', 'Unknown payment account.');
            try {
                $event = $impl->parseWebhook($model->toAccount(), $request->getContent(), $request->headers->all(), $request->query());
            } catch (UnreadableSecret) {
                throw Problem::make(401, 'invalid-signature', 'The account\'s webhook secret can\'t be read. Make a new one.');
            } catch (InvalidGatewayWebhook $e) {
                throw $e->unauthorized ? Problem::make(401, 'invalid-signature', $e->getMessage()) : Problem::unprocessable('invalid-payload', $e->getMessage());
            }

            return response()->json(['outcome' => $links->event($model->id, $impl->key(), $event)]);
        });
    }
}
