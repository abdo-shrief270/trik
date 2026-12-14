<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\LabStores;
use Modules\Commerce\Domain\Platform as StorePlatform;
use Modules\Confirmation\Application\LabSetup;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\WhatsApp\Application\LabNumbers;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * A lab environment (ADR 0014 §1): a sandbox workspace owned by the staff member, with a lab WhatsApp number, a lab
 * Shopify store and a lab EasyOrders store, all fenced from the outside world. Staff can open it in the seller app.
 */
final class LabEnvironments
{
    public function __construct(
        private readonly SandboxWorkspaces $sandbox,
        private readonly TenantContext $tenant,
        private readonly LabNumbers $numbers,
        private readonly LabStores $stores,
        private readonly LabSetup $confirmation,
    ) {}

    public function create(string $name, string $staffUserId): LabEnvironment
    {
        $workspace = $this->sandbox->create($name, $staffUserId);

        [$number, $shopify, $easyOrders] = $this->tenant->run($workspace->id, fn (): array => DB::transaction(function () use ($staffUserId): array {
            $number = $this->numbers->create();
            $this->confirmation->enable($number['id']); // like a pilot seller: store orders get confirmed over WhatsApp

            return [$number, $this->stores->create(StorePlatform::Shopify, $staffUserId), $this->stores->create(StorePlatform::EasyOrders, $staffUserId)];
        }));

        return LabEnvironment::query()->create([
            'workspace_id' => $workspace->id,
            'name' => $name,
            'created_by' => $staffUserId,
            'secrets' => [
                'number_id' => $number['id'],
                'number_secret' => $number['secret'],
                'shopify_store_id' => $shopify['id'],
                'shopify_domain' => $shopify['domain'],
                'easyorders_store_id' => $easyOrders['id'],
                'easyorders_store_uuid' => $easyOrders['domain'],
                'easyorders_hook' => (string) $easyOrders['hook'],
            ],
            // the lab customer: a made-up number (lab sends never leave the server)
            'state' => ['customer' => '2010000'.str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT)],
        ]);
    }

    /** Deletes the environment and everything in its sandbox workspace (only ever a sandbox one). */
    public function delete(LabEnvironment $env): void
    {
        $this->sandbox->delete($env->workspace_id);
    }

    /**
     * Its secrets unreadable (an APP_KEY rotation left the row behind, #362): listed with `secrets_readable: false` and
     * no number or stores, so one such row doesn't break the list. Using it still fails closed (409 secret-unreadable).
     *
     * @return array<string, mixed>
     */
    public static function present(LabEnvironment $env): array
    {
        try {
            $secrets = $env->labSecrets();
        } catch (UnreadableSecret $e) {
            report($e);
            $secrets = null;
        }

        return [
            'id' => $env->id,
            'name' => $env->name,
            'workspace_id' => $env->workspace_id,
            'created_by' => $env->created_by,
            'created_at' => $env->created_at->toIso8601String(),
            'customer_phone' => '+'.($env->state['customer'] ?? ''),
            'whatsapp_number_id' => $secrets === null ? null : $secrets['number_id'],
            'shopify_domain' => $secrets === null ? null : $secrets['shopify_domain'],
            'easyorders_store_id' => $secrets === null ? null : $secrets['easyorders_store_uuid'],
            'secrets_readable' => $secrets !== null,
            'has' => [
                'shopify_order' => isset($env->state['shopify_order']),
                'easyorders_order' => isset($env->state['easyorders_order']),
            ],
        ];
    }
}
