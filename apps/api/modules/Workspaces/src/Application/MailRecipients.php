<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Sharding\Catalog;

/**
 * The language and name for a workspace's emails (ui-refresh E1–E16): each person gets theirs (`users.locale`, #89);
 * an address with no account (an invited person, an accounting mailbox) gets the workspace's, which is its first
 * owner's. Never both languages in one email. Who an email goes to stays the sender's decision.
 */
final class MailRecipients
{
    /**
     * @param  array<array-key, mixed>  $emails
     * @return list<MailRecipient> one per address, lower-cased, in the order given
     */
    public function of(string $workspaceId, array $emails): array
    {
        $emails = array_values(array_unique(array_filter(array_map(fn (mixed $e): string => mb_strtolower(trim((string) $e)), $emails), fn (string $e): bool => $e !== '')));
        if ($emails === []) {
            return [];
        }
        // addresses are stored in lower case (sign-up, email change)
        $people = Catalog::table('users')->whereIn('email', $emails)->get(['email', 'name', 'locale'])->keyBy('email');
        $fallback = null;
        $out = [];
        foreach ($emails as $email) {
            $user = $people->get($email);
            $out[] = $user !== null
                ? new MailRecipient($email, (string) $user->name, self::known($user->locale))
                : new MailRecipient($email, '', $fallback ??= $this->workspaceLocale($workspaceId));
        }

        return $out;
    }

    /** The workspace's language: its first owner's; Arabic when it has none. */
    public function workspaceLocale(string $workspaceId): string
    {
        return self::known(Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.workspace_id', $workspaceId)->where('m.role', 'owner')->orderBy('m.created_at')->orderBy('m.id')->value('u.locale'));
    }

    private static function known(mixed $locale): string
    {
        return $locale === 'en' ? 'en' : 'ar';
    }
}
