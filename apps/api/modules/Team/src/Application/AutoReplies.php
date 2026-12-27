<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Automations\KeywordAnswers;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Inbox\Application\ConversationReader;
use Modules\Inbox\Application\Events\CustomerWrote;
use Modules\Team\Domain\CustomerLanguage;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;

/**
 * Welcome and away messages (#132), both off by default. Outside working hours the away message answers; otherwise a
 * new (or reopened) conversation gets the welcome message. Free-form text: the customer just wrote, so the 24-hour
 * window is open. In Arabic or English, as the customer wrote (the other language when only one is set).
 *
 * Never twice for one customer message (a unique key on it), at most one automatic message per contact per cooldown,
 * whatever the kind (welcome or away share it; default 12 hours, a per-contact lock against two batches at once),
 * never to a contact who opted out
 * (ContactConsents: utility), and it doesn't count as an answer (the conversation stays unread and waiting).
 * A published keyword rule that answers the message (Automations, #131) wins over the welcome message; the away message
 * still goes.
 */
final class AutoReplies
{
    /** One that couldn't be sent for this long isn't sent any more: "we are closed now" isn't true for ever. */
    private const int GOOD_FOR_SECONDS = 600;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkingHours $hours,
        private readonly ContactConsents $consents,
        private readonly ContactDirectory $contacts,
        private readonly ConversationReader $conversations,
        private readonly SendMessage $send,
        private readonly KeywordAnswers $keywordAnswers,
    ) {}

    /** @return string|null the kind sent (welcome, away) */
    public function handle(CustomerWrote $wrote, TeamSettings $settings): ?string
    {
        if ((! $settings->welcome_enabled && ! $settings->away_enabled) || $wrote->numberId === null) {
            return null;
        }
        $kind = $settings->away_enabled && ! $this->hours->isOpen(now(), $settings)
            ? 'away'
            : ($settings->welcome_enabled && $wrote->opened !== null ? 'welcome' : null);
        if ($kind === null || ($kind === 'welcome' && $this->keywordAnswers->answers($this->tenant->require(), $wrote->text))) {
            return null;
        }
        $text = CustomerLanguage::pick($kind === 'away' ? $settings->away_text : $settings->welcome_text, CustomerLanguage::guess($wrote->text));
        if ($text === null || ! $this->consents->mayReceive($wrote->contactId, ConsentPurpose::Utility)) {
            return null;
        }

        try {
            return DB::transaction(function () use ($wrote, $settings, $kind, $text): ?string {
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['team-auto:'.$wrote->contactId]);
                // one shared cooldown, whatever the kind (owner decision 2026-12-18, #544): a welcome then an away
                // message an hour later is two automatic messages, and the customer gets only the first
                $recent = DB::table('team_auto_messages')
                    ->where('contact_id', $wrote->contactId)
                    ->where('created_at', '>', now()->subHours($settings->auto_message_cooldown_hours))
                    ->exists();
                if ($recent || ! $this->conversations->windowForContact($wrote->contactId)['open']) {
                    return null;
                }
                $id = (string) Str::uuid7();
                $claimed = DB::table('team_auto_messages')->insertOrIgnore([
                    'id' => $id, 'workspace_id' => $this->tenant->require(), 'contact_id' => $wrote->contactId, 'kind' => $kind,
                    'inbound_message_id' => $wrote->messageId, 'created_at' => now(),
                ]);
                $phone = $this->contacts->find([$wrote->contactId])[$wrote->contactId]['phone'] ?? null;
                if ($claimed === 0 || $phone === null) {
                    return null; // already answered (a retry, a redelivery)
                }
                $message = $this->send->fromNumber((string) $wrote->numberId, PhoneNumber::fromString($phone), new TextMessage($text), automatic: true, goodUntil: now()->addSeconds(self::GOOD_FOR_SECONDS));
                DB::table('team_auto_messages')->where('id', $id)->update(['message_id' => $message->id]);

                return $kind;
            });
        } catch (Problem $e) {
            // a disconnected number: nothing to send from; the customer is still in the inbox
            Log::info('team.auto_reply_skipped', ['code' => $e->problemCode, 'conversation' => $wrote->conversationId]);

            return null;
        }
    }
}
