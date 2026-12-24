<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Encryption\UnreadableSecret;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\Inbound\NumberHealthUpdate;
use Modules\WhatsApp\Domain\MessagingTier;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Infrastructure\Models\NumberAlert;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * A number's health (#54): quality rating, messaging tier and how much of it the last 24 hours used, throughput, display
 * name and account status, policy flags. Refreshed from the provider by `whatsapp:health` (hourly) and by Meta's webhooks
 * (`phone_number_quality_update`, `account_update`, `phone_number_name_update`); a broadcast checks the tier as it is
 * queued. Alerts (NumberAlerts): the tier 80% used (once a day), a quality drop, a restriction or flag, a declined
 * name. Inside the number's workspace. Stateless (Octane).
 */
final class NumberHealth
{
    /** Alert when the last 24 hours reached this share of the tier. */
    public const float TIER_ALERT_SHARE = 0.8;

    private const array NEGATIVE_ACCOUNT_EVENTS = ['ACCOUNT_VIOLATION', 'ACCOUNT_RESTRICTION', 'DISABLED_UPDATE', 'ACCOUNT_DELETED'];

    public function __construct(private readonly ProviderRegistry $providers, private readonly NumberAlerts $alerts) {}

    /** Writes what the provider reported (no alerts: used when a number is connected). */
    public static function apply(WhatsAppNumber $number, NumberInfo $info): void
    {
        $status = $info->status !== null ? strtoupper($info->status) : null;
        $number->forceFill([
            'quality_rating' => MessagingTier::quality($info->qualityRating) ?? $number->quality_rating,
            'messaging_tier' => MessagingTier::normalise($info->messagingLimit) ?? $number->messaging_tier,
            'throughput_level' => $info->throughputLevel !== null ? strtoupper($info->throughputLevel) : $number->throughput_level,
            'name_status' => $info->nameStatus !== null ? strtoupper($info->nameStatus) : $number->name_status,
            'account_status' => $status ?? $number->account_status,
            // a connected number in good standing has no open policy flags (they came from account_update webhooks)
            'policy_flags' => $status === 'CONNECTED' && MessagingTier::quality($info->qualityRating) !== 'RED' ? [] : ($number->policy_flags ?? []),
            'health_checked_at' => now(),
            'health_error' => null,
        ])->save();
    }

    /**
     * Asks the provider (where it reports number info), then alerts on what changed. The provider is asked OUTSIDE any
     * transaction (its call takes seconds); the result is recorded in a short one that locks the number again and skips
     * a number disconnected meanwhile. Don't call it inside a transaction. $number is refreshed with what was saved.
     */
    public function refresh(WhatsAppNumber $number): void
    {
        [$info, $error] = [null, null];
        try {
            $adapter = $this->providers->for($number->toConnected());
            $info = $adapter->supports(Capability::NumberInfo) ? $adapter->numberInfo() : null;
        } catch (ProviderRequestFailed|UnreadableSecret $e) {
            $error = Str::limit($e->getMessage(), 250);
        }

        DB::transaction(function () use ($number, $info, $error): void {
            $locked = WhatsAppNumber::query()->whereKey($number->id)->where('status', 'active')->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            $before = $this->snapshot($locked);
            if ($info !== null) {
                self::apply($locked, $info);
            } else {
                $locked->forceFill(['health_checked_at' => now(), 'health_error' => $error])->save();
            }
            $this->evaluate($locked, $before);
            $number->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** A Meta account-level webhook about this number (or its whole WABA). */
    public function fromWebhook(WhatsAppNumber $number, NumberHealthUpdate $update): void
    {
        $before = $this->snapshot($number);
        $event = strtoupper($update->event);
        $changes = ['health_checked_at' => now()];

        if ($update->messagingTier !== null && ($tier = MessagingTier::normalise($update->messagingTier)) !== null) {
            $changes['messaging_tier'] = $tier;
        }
        if ($update->qualityRating !== null) {
            $changes['quality_rating'] = $update->qualityRating;
        }
        if ($update->nameStatus !== null) {
            $changes['name_status'] = $update->nameStatus;
        }
        if ($update->field === 'account_update' && in_array($event, self::NEGATIVE_ACCOUNT_EVENTS, true)) {
            $changes['policy_flags'] = array_values(array_unique([...($number->policy_flags ?? []), ...$update->policyFlags]));
            $changes['account_status'] = match ($event) {
                'ACCOUNT_RESTRICTION' => 'RESTRICTED',
                'DISABLED_UPDATE', 'ACCOUNT_DELETED' => 'DISABLED',
                default => 'FLAGGED',
            };
        }
        $number->forceFill($changes)->save();

        $this->evaluate($number, $before);
    }

    /**
     * Unique customers the number started (or kept) business-initiated conversations with in the last 24 hours: broadcast
     * sends and template messages (what Meta's tier counts), by phone.
     */
    public function recipients24h(WhatsAppNumber $number): int
    {
        $since = now()->subDay();

        return (int) (DB::selectOne(<<<'SQL'
            select count(*) as n from (
                select contact_phone from whatsapp_broadcast_sends
                 where workspace_id = ? and created_at > ? and number_id = ? and status <> 'cancelled'
                union
                select contact_phone from whatsapp_messages
                 where number_id = ? and created_at > ? and direction = 'out' and type = 'template'
            ) u
            SQL, [$number->workspace_id, $since, $number->id, $number->id, $since])->n ?? 0);
    }

    /**
     * The tier's use (#54, #554): the limit is the number's stored tier, or config `whatsapp.tier_limits` for it.
     *
     * @return array{tier: string|null, limit: int|null, used: int, share: float|null}
     */
    public function tierUsage(WhatsAppNumber $number): array
    {
        $limit = app(DailyBroadcastLimit::class)->tierLimit($number->id);
        $used = $limit === null ? 0 : $this->recipients24h($number);

        return ['tier' => $number->messaging_tier, 'limit' => $limit, 'used' => $used, 'share' => $limit ? round($used / max(1, $limit), 4) : null];
    }

    /** After a broadcast is queued: warns once a day when the number's last 24 hours reach 80% of its tier. */
    public function checkTier(WhatsAppNumber $number): void
    {
        if ($number->is_test) {
            return;
        }
        $usage = $this->tierUsage($number);
        if ($usage['limit'] !== null && $usage['limit'] > 0 && $usage['used'] >= self::TIER_ALERT_SHARE * $usage['limit']
            && ! $this->alerts->recent($number->id, 'tier_limit_near', 20)) {
            $this->alerts->raise($number, 'tier_limit_near', ['tier' => $usage['tier'], 'limit' => $usage['limit'], 'used' => $usage['used']]);
        }
    }

    /**
     * The panel: the stored health, the tier's use and throughput, and the latest alerts (each `dismissed` or not by
     * $userId).
     *
     * @return array<string, mixed>
     */
    public function present(WhatsAppNumber $number, ?string $userId = null): array
    {
        $alerts = NumberAlert::query()->where('number_id', $number->id)->orderByDesc('created_at')->limit(20)->get();
        $dismissed = $userId === null ? [] : $this->alerts->dismissedBy($userId, array_values($alerts->map(fn (NumberAlert $a): string => $a->id)->all()));
        $api = $number->toApi();

        return [
            'number_id' => $number->id,
            'test' => (bool) $number->is_test,
            ...$api['health'],
            'error' => $number->health_error,
            // a number on the seller's own Meta app: what is missing before its messages arrive
            ...array_diff_key(app(MetaApps::class)->describe([$number])[$number->id], ['webhook_url' => true]),
            'tier_usage' => $this->tierUsage($number),
            'messages_per_second' => SendRate::messagesPerSecond($number),
            'alerts' => $alerts->map(fn (NumberAlert $a): array => [...$a->toApi(), 'dismissed' => isset($dismissed[$a->id])])->values()->all(),
        ];
    }

    /** @return array{quality: string|null, account: string|null, name: string|null} */
    private function snapshot(WhatsAppNumber $number): array
    {
        return ['quality' => $number->quality_rating, 'account' => $number->account_status, 'name' => $number->name_status];
    }

    /** @param array{quality: string|null, account: string|null, name: string|null} $before */
    private function evaluate(WhatsAppNumber $number, array $before): void
    {
        if ($number->is_test) {
            return;
        }
        if (MessagingTier::qualityDropped($before['quality'], $number->quality_rating)) {
            $this->alerts->raise($number, 'quality_dropped', ['from' => $before['quality'], 'to' => $number->quality_rating]);
        }
        $account = strtoupper((string) $number->account_status);
        if ($account !== strtoupper((string) $before['account']) && in_array($account, ['FLAGGED', 'RESTRICTED', 'DISABLED'], true)) {
            $this->alerts->raise($number, $account === 'FLAGGED' ? 'number_flagged' : 'number_restricted', ['status' => $account, 'flags' => $number->policy_flags ?? []]);
        }
        if (strtoupper((string) $number->name_status) === 'DECLINED' && strtoupper((string) $before['name']) !== 'DECLINED') {
            $this->alerts->raise($number, 'name_declined', ['verified_name' => $number->verified_name]);
        }
        $this->checkTier($number);
    }
}
