<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Events\EventPublisher;
use App\Support\Events\IntegrationEvent;
use App\Support\Privacy\PersonalDataMask;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Infrastructure\Models\Contact;

/**
 * A contact as the public API (#284) and webhooks (#285) show it: one shape for both. Phones and emails masked unless
 * the caller may see them (a key's `contacts.pii` scope, PersonalDataMask). `contact.created` / `contact.updated` are
 * announced after the change commits (IntegrationEvent).
 */
final class PublicContact
{
    /** @return array<string, mixed> */
    public static function present(Contact $c, ?bool $reveal = null): array
    {
        $reveal ??= PersonalDataMask::reveals();

        return [
            'id' => $c->id, 'name' => $c->name, 'phone' => PersonalDataMask::phone($c->phone, $reveal), 'email' => PersonalDataMask::email($c->email, $reveal),
            'language' => $c->language, 'attributes' => (object) $c->customAttributes(), 'blocked' => $c->blocked_at !== null, 'flagged' => $c->flagged_at !== null,
            'created_at' => $c->created_at?->toIso8601String(), 'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    /** `contact.updated`, after commit, with what changed (`updated`, `blocked`, `unblocked`, `flagged`, `unflagged`). */
    public static function announceUpdate(Contact $c, string $change): void
    {
        $workspaceId = $c->workspace_id;
        $data = ['contact' => self::present($c, true), 'change' => $change];
        DB::afterCommit(fn () => app(EventPublisher::class)->publish(new IntegrationEvent($workspaceId, 'contact.updated', $data)));
    }

    /**
     * `contact.created` for contacts a batch just inserted (ContactDirectory::resolve), after commit.
     *
     * @param  list<array{id: string, phone: string, name: string|null}>  $created
     */
    public static function announceCreated(string $workspaceId, array $created): void
    {
        if ($created === []) {
            return;
        }
        $at = now()->toIso8601String();
        DB::afterCommit(function () use ($workspaceId, $created, $at): void {
            foreach ($created as $c) {
                app(EventPublisher::class)->publish(new IntegrationEvent($workspaceId, 'contact.created', ['contact' => [
                    'id' => $c['id'], 'name' => $c['name'], 'phone' => $c['phone'], 'created_at' => $at,
                ]]));
            }
        });
    }
}
