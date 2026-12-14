<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Sharding\Catalog;
use Modules\Billing\Infrastructure\Models\BillingContact;
use Modules\Workspaces\Application\AuditLog;

/**
 * The organization's billing contact (#371): one email, company name, tax id and address, printed on every invoice of
 * the organization's workspaces (plans stay per workspace). Set by organization owners and the `billing` role;
 * audited in the organization log (`billing.contact_changed`).
 */
final class BillingContacts
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @return array{email: string, company_name: string|null, tax_id: string|null, address: string|null, updated_at: string|null}|null */
    public function forOrganization(string $organizationId): ?array
    {
        $c = BillingContact::query()->find($organizationId);

        return $c === null ? null : [
            'email' => $c->email,
            'company_name' => $c->company_name,
            'tax_id' => $c->tax_id,
            'address' => $c->address,
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    /** @return array{email: string, company_name: string|null, tax_id: string|null, address: string|null, updated_at: string|null}|null */
    public function forWorkspace(string $workspaceId): ?array
    {
        $organizationId = Catalog::table('workspaces')->where('id', $workspaceId)->value('organization_id');

        return $organizationId === null ? null : $this->forOrganization((string) $organizationId);
    }

    /**
     * @param  array{email: string, company_name?: string|null, tax_id?: string|null, address?: string|null}  $data
     * @return array{email: string, company_name: string|null, tax_id: string|null, address: string|null, updated_at: string|null}
     */
    public function update(string $organizationId, array $data, string $actorId): array
    {
        Catalog::transaction(function () use ($organizationId, $data, $actorId): void {
            BillingContact::query()->updateOrCreate(['organization_id' => $organizationId], [
                'email' => mb_strtolower(trim($data['email'])),
                'company_name' => self::clean($data['company_name'] ?? null),
                'tax_id' => self::clean($data['tax_id'] ?? null),
                'address' => self::clean($data['address'] ?? null),
                'updated_by' => $actorId,
            ]);
            // which fields changed is enough: the values are on the contact itself
            $this->audit->organization($organizationId, 'billing.contact_changed', $actorId, data: ['fields' => array_keys($data)]);
        });

        return $this->forOrganization($organizationId) ?? throw new \LogicException('The contact was just saved.');
    }

    private static function clean(?string $value): ?string
    {
        $value = $value !== null ? trim($value) : null;

        return $value === '' ? null : $value;
    }
}
