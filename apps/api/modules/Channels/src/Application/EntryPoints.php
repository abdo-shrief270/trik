<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Channels\Application\Jobs\RecordEntry;
use Modules\Channels\Domain\AdSourceUrl;
use Modules\Channels\Domain\RefToken;
use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\Contacts\Application\ContactDirectory;
use Modules\WhatsApp\Application\Events\MessageReceived;

/**
 * Where conversations come from (#139, #243): a customer message carrying a chat link's ref ("ref: k7x2q9ab3m"), or
 * Meta's `referral` (a Click-to-WhatsApp ad or a Page's post). The webhook drain only looks at the text (no query);
 * matching messages are recorded on the queue (RecordEntry), once per message.
 */
final class EntryPoints
{
    public function __construct(private readonly ContactDirectory $contacts, private readonly TenantContext $tenant, private readonly Handoffs $handoffs) {}

    /** MessageReceived (at the end of the drain's batch): a regex on the text, a job only when something matches. */
    public static function messageReceived(MessageReceived $event): void
    {
        $code = RefToken::find($event->message->text);
        $referral = $event->message->raw['referral'] ?? null;
        if ($code === null && ! is_array($referral)) {
            return;
        }
        RecordEntry::dispatch(
            $event->messageId,
            $event->message->from,
            $event->message->timestamp > 0 ? $event->message->timestamp : now()->getTimestamp(),
            $code,
            is_array($referral) ? self::ad($referral) : null,
            $event->numberId,
        );
    }

    /**
     * Records the entry as the contact's newest touch (a chat link wins over an ad on the same message). A ref of
     * another workspace, of another number than the one the customer wrote to, or of no link, is ignored.
     *
     * @param  array{source_type: string|null, source_id: string|null, source_url: string|null, headline: string|null, ctwa_clid: string|null}|null  $ad
     */
    public function record(string $messageId, string $phone, int $at, ?string $code, ?array $ad, ?string $numberId = null): void
    {
        $contactId = $this->contacts->idForPhone($phone);
        $link = $code === null ? null : ChatLink::query()->where('code', $code)
            ->when($numberId !== null, fn ($q) => $q->where('number_id', $numberId))->first();
        // not a chat link's code: maybe a website chat's "continue on WhatsApp" (#275), which came through its chat link
        if ($link === null && $code !== null && $contactId !== null) {
            $link = $this->handoffs->claim($code, $contactId, $numberId);
        }
        if ($contactId === null || ($link === null && $ad === null)) {
            return;
        }

        DB::table('channels_touches')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'workspace_id' => $this->tenant->require(),
            'contact_id' => $contactId,
            'kind' => $link !== null ? 'chat_link' : 'ad',
            'chat_link_id' => $link?->id,
            'campaign_id' => $link?->campaign_id,
            'ad' => $link === null && $ad !== null ? json_encode($ad, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'message_id' => $messageId,
            'at' => CarbonImmutable::createFromTimestamp($at)->utc(),
            'created_at' => now(),
        ]);
    }

    /**
     * Meta's referral, the fields we keep (bounded): no image or video URLs, nothing about the person.
     *
     * @param  array<mixed>  $referral
     * @return array{source_type: string|null, source_id: string|null, source_url: string|null, headline: string|null, ctwa_clid: string|null}
     */
    public static function ad(array $referral): array
    {
        $field = fn (string $key, int $max): ?string => is_scalar($referral[$key] ?? null) && trim((string) $referral[$key]) !== '' ? mb_substr(trim((string) $referral[$key]), 0, $max) : null;

        return [
            'source_type' => $field('source_type', 20),
            'source_id' => $field('source_id', 100),
            'source_url' => AdSourceUrl::https($field('source_url', 500)),
            'headline' => $field('headline', 200),
            'ctwa_clid' => $field('ctwa_clid', 200),
        ];
    }
}
