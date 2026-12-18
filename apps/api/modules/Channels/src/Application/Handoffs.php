<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use Illuminate\Support\Facades\DB;
use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\Channels\Infrastructure\Models\Handoff;

/**
 * The website chat's "continue on WhatsApp" (#275), seen from WhatsApp: the customer sent a hand-off's code from their
 * number. Once, before it expires, and only on the chat link's own number: the hand-off records the WhatsApp customer,
 * and the visitor's identity gets them as a suggestion (`suggested_contact_id`) unless someone already linked it. The
 * entry is then recorded as the chat link's (the same attribution as any chat link).
 */
final class Handoffs
{
    public function claim(string $code, string $contactId, ?string $numberId): ?ChatLink
    {
        return DB::transaction(function () use ($code, $contactId, $numberId): ?ChatLink {
            $handoff = Handoff::query()->where('code', $code)->whereNull('claimed_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            $link = $handoff === null ? null : ChatLink::query()->whereKey($handoff->chat_link_id)
                ->when($numberId !== null, fn ($q) => $q->where('number_id', $numberId))->first();
            if ($handoff === null || $link === null) {
                return null;
            }
            $handoff->update(['contact_id' => $contactId, 'claimed_at' => now()]);
            DB::table('channels_identities')->where('id', $handoff->identity_id)->whereNull('contact_id')
                ->update(['suggested_contact_id' => $contactId, 'updated_at' => now()]);

            return $link;
        });
    }
}
