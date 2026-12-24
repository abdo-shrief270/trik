<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Sharding\ShardMirror;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use DateTimeZone;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Currency;
use Modules\Workspaces\Application\Events\WorkspaceCountryChanged;
use Modules\Workspaces\Infrastructure\Models\Workspace;

/**
 * Local formats of a workspace (#92): time zone (default Africa/Cairo) and currency (default EGP), and since #296 its
 * country (EG, or a Gulf country: SA, AE, KW, QA, BH, OM: the calling code a typed local number gets, the address data) and calendar (gregorian or hijri:
 * how the apps show dates; the API always speaks ISO 8601 Gregorian). Read by the risk score (the hour an order was
 * placed), the messages Trik sends customers (amounts) and the phone parsing of what people type.
 */
final class WorkspaceLocale
{
    public const DEFAULT_TIMEZONE = 'Africa/Cairo';

    public const DEFAULT_CURRENCY = 'EGP';

    public const CURRENCIES = ['EGP', 'SAR', 'AED', 'KWD', 'QAR', 'BHD', 'OMR', 'JOD', 'USD', 'EUR'];

    public const DEFAULT_COUNTRY = 'EG';

    public const DEFAULT_CALENDAR = 'gregorian';

    public const CALENDARS = ['gregorian', 'hijri'];

    /** How amounts are written in Arabic messages. */
    private const SYMBOLS_AR = ['EGP' => 'ج.م', 'SAR' => 'ر.س', 'AED' => 'د.إ', 'KWD' => 'د.ك', 'QAR' => 'ر.ق', 'BHD' => 'د.ب', 'OMR' => 'ر.ع', 'JOD' => 'د.أ'];

    public function __construct(private readonly AuditLog $audit, private readonly ShardMirror $mirror, private readonly Shards $shards) {}

    /** @return array{timezone: string, currency: string, country: string, calendar: string} */
    public function get(string $workspaceId): array
    {
        // workspaces is a registry table (no RLS); each shard keeps a copy of its rows
        $row = Workspace::query()->whereKey($workspaceId)->first(['timezone', 'currency', 'country', 'calendar']);
        $text = fn (string $column, string $default): string => is_string($row?->getAttribute($column)) ? trim($row->getAttribute($column)) : $default;

        return [
            'timezone' => $text('timezone', self::DEFAULT_TIMEZONE),
            'currency' => $text('currency', self::DEFAULT_CURRENCY),
            'country' => $text('country', self::DEFAULT_COUNTRY),
            'calendar' => $text('calendar', self::DEFAULT_CALENDAR),
        ];
    }

    /**
     * The settings with what the apps derive from them (#296): the country's calling code and the currency's minor-unit
     * digits (amounts are integers in minor units: 2 for EGP, SAR and AED, 3 for KWD, BHD, OMR and JOD). `without_store`:
     * the shop said it has no store to connect.
     *
     * @return array{timezone: string, currency: string, country: string, calendar: string, calling_code: string, currency_minor_digits: int, without_store: bool}
     */
    public function present(string $workspaceId): array
    {
        $settings = $this->get($workspaceId);

        return [...$settings, 'calling_code' => self::codeFor($settings['country']), 'currency_minor_digits' => Currency::minorDigits($settings['currency']), 'without_store' => $this->withoutStore($workspaceId)];
    }

    /** The shop sells without a store: the setup's store step is done. */
    public function withoutStore(string $workspaceId): bool
    {
        return (bool) Workspace::query()->whereKey($workspaceId)->value('without_store');
    }

    public function setWithoutStore(string $workspaceId, bool $without, ?string $actorId): void
    {
        $before = $this->withoutStore($workspaceId);
        if ($before === $without) {
            return;
        }
        $this->shards->catalogTransaction(function () use ($workspaceId, $before, $without, $actorId): void {
            Workspace::query()->whereKey($workspaceId)->update(['without_store' => $without]);
            $this->mirror->workspace($workspaceId);
            $this->audit->workspace($workspaceId, 'workspace.settings_changed', $actorId, data: ['from' => ['without_store' => $before], 'to' => ['without_store' => $without]]);
        });
    }

    /**
     * The calling code a local number typed in this workspace gets (`0512345678` → `966512345678` in a Saudi workspace).
     * Egypt keeps the configured default (`whatsapp.default_country_code`).
     */
    public function callingCode(?string $workspaceId): string
    {
        return self::codeFor($workspaceId === null ? self::DEFAULT_COUNTRY : $this->get($workspaceId)['country']);
    }

    /** The active workspace's calling code (the configured default outside a workspace): for what people type. */
    public static function localCallingCode(): string
    {
        return app(self::class)->callingCode(app(TenantContext::class)->id());
    }

    private static function codeFor(string $country): string
    {
        $c = Country::tryFrom($country);

        return $c === null || $c === Country::Egypt ? (string) config('whatsapp.default_country_code', '20') : $c->callingCode();
    }

    public function timezone(string $workspaceId): string
    {
        return $this->get($workspaceId)['timezone'];
    }

    /**
     * @param  array{timezone?: string, currency?: string, country?: string, calendar?: string}  $changes
     * @return array{timezone: string, currency: string, country: string, calendar: string}
     */
    public function update(string $workspaceId, array $changes, ?string $actorId): array
    {
        $before = $this->get($workspaceId);
        $after = [...$before, ...array_intersect_key($changes, $before)];
        if ($after === $before) {
            return $before;
        }

        $this->shards->catalogTransaction(function () use ($workspaceId, $before, $after, $actorId): void {
            Workspace::query()->whereKey($workspaceId)->update($after);
            $this->mirror->workspace($workspaceId);
            $this->audit->workspace($workspaceId, 'workspace.settings_changed', $actorId, data: ['from' => array_diff_assoc($before, $after), 'to' => array_diff_assoc($after, $before)]);
        });
        if ($after['country'] !== $before['country']) {
            // after the commit: Billing audits whether the billing currency follows the new country (#147)
            event(new WorkspaceCountryChanged($workspaceId, $before['country'], $after['country'], $actorId));
        }

        return $after;
    }

    public static function validTimezone(string $tz): bool
    {
        return in_array($tz, DateTimeZone::listIdentifiers(), true);
    }

    /** "950 ج.م" (Arabic) or "950 EGP": Western digits, minor units in (three digits for KWD, BHD, OMR, JOD). */
    public static function money(int $minor, string $currency, string $language = 'ar'): string
    {
        return Currency::major($minor, $currency).' '.($language === 'ar' ? (self::SYMBOLS_AR[$currency] ?? $currency) : $currency);
    }
}
