<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Domain\Country;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Subscription;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\Events\WorkspaceCountryChanged;
use Modules\Workspaces\Application\WorkspaceLocale;
use Throwable;

/**
 * The currency a workspace is billed in (#147, owner decision 2026-12-18): its **country** decides, never the display
 * currency of Settings → Localisation (a seller could pick a cheaper one). In order:
 *
 * 1. **override**: set by Trik HQ (`PUT /v1/admin/workspaces/{ws}/billing/currency`, owner staff, audited);
 * 2. **locked**: once the workspace has had a paid (non-trial) term or a paid invoice, the currency it was billed in
 *    then (`billing_currency_locked_at`): a country change no longer moves it, only HQ can;
 * 3. **previous**: what the workspace was billed in before this rule (the migration's backfill), while its country is
 *    the one it had then;
 * 4. **country**: Egypt EGP, Saudi Arabia SAR, the UAE AED (a country whose currency plans can be priced in), else
 *    `billing.fallback_currency` (USD).
 *
 * A running paid term keeps its subscription's currency whatever this says (ChangePlan::paidTermRunning): a new billing
 * currency applies from the next renewal. The state lives on the subscription row (the workspace's shard); a workspace
 * without one yet follows its country. Read inside the workspace (row-level security). Stateless (Octane).
 */
final class BillingCurrencies
{
    public const array SOURCES = ['override', 'locked', 'previous', 'country'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspaceLocale $locale,
        private readonly AuditLog $audit,
    ) {}

    /** The plan currency of a country (EG → EGP, SA → SAR, AE → AED), else the fallback (USD). */
    public static function ofCountry(string $country): string
    {
        $currency = Country::tryFrom(strtoupper(trim($country)))?->currency();

        return $currency !== null && in_array($currency, Plans::CURRENCIES, true) ? $currency : Plans::fallbackCurrency();
    }

    public function current(string $workspaceId): string
    {
        return $this->describe($workspaceId)['currency'];
    }

    /** The columns resolve() reads, as on the subscription row. */
    public const array COLUMNS = ['billing_currency', 'billing_currency_country', 'billing_currency_locked_at', 'billing_currency_override', 'billing_currency_override_at'];

    /**
     * The billing currency with where it comes from (HQ and the seller's billing summary). Reads the subscription row, or
     * for a workspace without one, Trik HQ's override waiting for it (pending()).
     *
     * @return array{currency: string, source: 'override'|'locked'|'previous'|'country', country: string, country_currency: string, override: string|null, override_at: string|null, locked_at: string|null}
     */
    public function describe(string $workspaceId): array
    {
        return self::resolve($this->state($workspaceId), $this->locale->get($workspaceId)['country']);
    }

    /**
     * describe() for a subscription already read (the billing summary, the offer, HQ): its own columns, no second read
     * of the row (#591 follow-up); only the workspace's country is read.
     *
     * @return array{currency: string, source: 'override'|'locked'|'previous'|'country', country: string, country_currency: string, override: string|null, override_at: string|null, locked_at: string|null}
     */
    public function describeSubscription(Subscription $sub): array
    {
        $row = [];
        foreach (self::COLUMNS as $column) {
            $value = $sub->getAttribute($column);
            $row[$column] = $value instanceof DateTimeInterface ? CarbonImmutable::instance($value)->toIso8601String() : $value;
        }

        return self::resolve((object) $row, $this->locale->get($sub->workspace_id)['country']);
    }

    /** The subscription row's billing-currency columns, or the pending override's for a workspace without one. */
    private function state(string $workspaceId): ?object
    {
        return $this->tenant->run($workspaceId, function () use ($workspaceId): ?object {
            $row = DB::table('billing_subscriptions')->where('workspace_id', $workspaceId)->first(self::COLUMNS);
            $pending = $row === null ? self::pending($workspaceId) : null;

            return $row ?? ($pending !== null ? (object) $pending : null);
        });
    }

    /**
     * Trik HQ's override set before the workspace had a subscription (#591 follow-up: setting it starts no trial), as the
     * subscription's columns; Subscriptions::ensure() moves it onto the row it creates. Inside the workspace.
     *
     * @return array{billing_currency_override: string, billing_currency_override_at: string}|null
     */
    public static function pending(string $workspaceId, bool $lock = false): ?array
    {
        $query = DB::table('billing_currency_overrides')->where('workspace_id', $workspaceId);
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['currency', 'set_at']);

        return $row === null ? null : ['billing_currency_override' => (string) $row->currency, 'billing_currency_override_at' => (string) $row->set_at];
    }

    /**
     * Serialises starting a subscription with setting an override before there is one (a transaction-scoped advisory
     * lock on the workspace's shard): an override set while the trial starts is never left behind. In a transaction.
     */
    public static function lockStart(string $workspaceId): void
    {
        DB::statement('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['billing-subscription-start:'.$workspaceId]);
    }

    /**
     * @return array{currency: string, source: 'override'|'locked'|'previous'|'country', country: string, country_currency: string, override: string|null, override_at: string|null, locked_at: string|null}
     */
    public static function resolve(?object $row, string $country): array
    {
        $valid = static fn (mixed $c): ?string => is_string($c) && in_array(strtoupper(trim($c)), Plans::CURRENCIES, true) ? strtoupper(trim($c)) : null;
        $countryCurrency = self::ofCountry($country);
        $r = $row === null ? [] : get_object_vars($row);
        $override = $valid($r['billing_currency_override'] ?? null);
        $pinned = $valid($r['billing_currency'] ?? null);
        $lockedAt = self::iso($r['billing_currency_locked_at'] ?? null);
        $pinnedCountry = $r['billing_currency_country'] ?? null;
        $pinnedFor = is_string($pinnedCountry) ? strtoupper(trim($pinnedCountry)) : null;

        [$currency, $source] = match (true) {
            $override !== null => [$override, 'override'],
            $pinned !== null && $lockedAt !== null => [$pinned, 'locked'],
            $pinned !== null && $pinnedFor === strtoupper(trim($country)) => [$pinned, 'previous'],
            default => [$countryCurrency, 'country'],
        };

        return [
            'currency' => $currency,
            'source' => $source,
            'country' => strtoupper(trim($country)),
            'country_currency' => $countryCurrency,
            'override' => $override,
            'override_at' => self::iso($r['billing_currency_override_at'] ?? null),
            'locked_at' => $lockedAt,
        ];
    }

    /**
     * Locks the billing currency once the workspace pays (the caller saves the row, under its lock): a paid term is
     * running, or $paid (an invoice was paid). The currency is the subscription's (what it is billed in now). No-op when
     * already locked or still in the trial without a paid invoice.
     */
    public function lockIfPaid(Subscription $sub, bool $paid = false): void
    {
        if ($sub->getAttribute('billing_currency_locked_at') !== null) {
            return;
        }
        if (! $paid && ! in_array($sub->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)) {
            return;
        }
        $sub->forceFill([
            'billing_currency' => Plans::subscriptionCurrency($sub),
            'billing_currency_country' => $this->locale->get($sub->workspace_id)['country'],
            'billing_currency_locked_at' => now(),
        ]);
    }

    /**
     * A seller changed the workspace's country (after the catalog commit): written to the workspace's audit log when it
     * touches billing, as `billing.currency_changed` (the billing currency follows: no paid term or paid invoice yet) or
     * `billing.currency_kept` (it doesn't: locked by a payment or set by Trik HQ). The rule itself is read from the row
     * (resolve()), so a lost event only loses the audit line, never the rule. Never fails the settings change.
     */
    public function countryChanged(WorkspaceCountryChanged $event): void
    {
        try {
            $row = $this->state($event->workspaceId);
            $before = self::resolve($row, $event->from);
            $after = self::resolve($row, $event->to);
            if ($before['currency'] !== $after['currency']) {
                $this->audit->workspace($event->workspaceId, 'billing.currency_changed', $event->actorId, data: [
                    'country' => ['from' => $event->from, 'to' => $event->to], 'currency' => ['from' => $before['currency'], 'to' => $after['currency']],
                ]);
            } elseif ($after['source'] === 'override' || $after['source'] === 'locked') {
                if ($after['country_currency'] !== $after['currency']) {
                    $this->audit->workspace($event->workspaceId, 'billing.currency_kept', $event->actorId, data: [
                        'country' => ['from' => $event->from, 'to' => $event->to], 'currency' => $after['currency'],
                        'reason' => $after['source'] === 'override' ? 'set_by_trik' : 'paid',
                    ]);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function iso(mixed $at): ?string
    {
        return is_string($at) || $at instanceof DateTimeInterface ? CarbonImmutable::parse($at)->toIso8601String() : null;
    }
}
