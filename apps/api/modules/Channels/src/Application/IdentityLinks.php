<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Modules\Channels\Infrastructure\Models\Identity;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Workspaces\Application\AuditLog;

/**
 * Linking a Messenger, Instagram or website chat person to a customer (WP26): only by a person on the team, never
 * automatically (a WhatsApp hand-off only suggests one). Linked, the conversation shows that customer (their panel,
 * orders and notes); the conversations stay apart (each channel keeps its own thread) and nothing is merged. Unlinking
 * puts it back as it was. Audited.
 */
final class IdentityLinks
{
    public function __construct(private readonly TenantContext $tenant, private readonly ContactDirectory $contacts, private readonly AuditLog $audit) {}

    /** @return array<string, mixed> */
    public function show(string $identityId): array
    {
        $identity = Identity::query()->find($identityId) ?? throw Problem::notFound();

        return self::present($identity);
    }

    /** @return array<string, mixed> */
    public function link(string $identityId, string $contactId, ?string $userId): array
    {
        $identity = Identity::query()->find($identityId) ?? throw Problem::notFound();
        if ($this->contacts->find([$contactId]) === []) {
            throw Problem::invalid(['contact_id' => ['Not a customer of this workspace.']]);
        }
        $identity->update(['contact_id' => $contactId, 'linked_by' => $userId, 'linked_at' => now()]);
        $this->audit->workspace($this->tenant->require(), 'channels.identity_linked', $userId, data: ['identity_id' => $identity->id, 'contact_id' => $contactId, 'channel' => $identity->channel->value]);

        return self::present($identity);
    }

    /** @return array<string, mixed> */
    public function unlink(string $identityId, ?string $userId): array
    {
        $identity = Identity::query()->find($identityId) ?? throw Problem::notFound();
        $was = $identity->contact_id;
        $identity->update(['contact_id' => null, 'linked_by' => null, 'linked_at' => null]);
        if ($was !== null) {
            $this->audit->workspace($this->tenant->require(), 'channels.identity_unlinked', $userId, data: ['identity_id' => $identity->id, 'contact_id' => $was, 'channel' => $identity->channel->value]);
        }

        return self::present($identity);
    }

    /** @return array<string, mixed> */
    public static function present(Identity $i): array
    {
        return [
            'id' => $i->id,
            'channel' => $i->channel->value,
            'account_id' => $i->account_id,
            'name' => $i->name,
            'username' => $i->username,
            'contact_id' => $i->contact_id,
            'linked_by' => $i->linked_by,
            'linked_at' => $i->linked_at?->toIso8601String(),
            'suggested_contact_id' => $i->suggested_contact_id,
            'last_inbound_at' => $i->last_inbound_at?->toIso8601String(),
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }
}
