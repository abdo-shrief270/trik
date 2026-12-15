<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Modules\Analytics\Infrastructure\Models\DigestPreference;
use Modules\Analytics\Infrastructure\Notifications\DailyDigestNotice;
use Modules\Inbox\Application\ConversationRouting;
use Modules\MessageCosts\Application\CostReport;
use Modules\Orders\Application\OrderReports;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Application\WorkspaceMembers;

/**
 * The daily digest (#226): yesterday's key numbers by email, at `analytics.digest_hour` (09:00) in the workspace's time
 * zone. Who gets it: members who may see reports (`analytics.reports.view`) and turned it on, or, until they choose,
 * owners and admins. Once per member and day (`analytics_digest_sends`), whatever retries; a day with nothing to say
 * (no orders, conversations or message costs) sends nothing. Inside the workspace.
 */
final class Digest
{
    public const string PERMISSION = 'analytics.reports.view';

    public function __construct(
        private readonly WorkspaceMembers $members,
        private readonly PermissionRegistry $permissions,
        private readonly WorkspaceLocale $locale,
        private readonly OrderReports $orders,
        private readonly ConversationRouting $conversations,
        private readonly CostReport $costs,
    ) {}

    /** @return array{enabled: bool, default: bool, hour: int, timezone: string} */
    public function preference(string $workspaceId, string $userId): array
    {
        $access = $this->members->all($workspaceId)[$userId] ?? null;
        $default = $access !== null && in_array($access->role, ['owner', 'admin'], true);
        $row = DigestPreference::query()->where('user_id', $userId)->first();

        return [
            'enabled' => $row === null ? $default : $row->enabled,
            'default' => $row === null,
            'hour' => self::hour(),
            'timezone' => $this->locale->timezone($workspaceId),
        ];
    }

    /** @return array{enabled: bool, default: bool, hour: int, timezone: string} */
    public function set(string $workspaceId, string $userId, bool $enabled): array
    {
        DB::table('analytics_digest_preferences')->upsert(
            [['workspace_id' => $workspaceId, 'user_id' => $userId, 'enabled' => $enabled, 'updated_at' => now()]],
            ['workspace_id', 'user_id'], ['enabled', 'updated_at'],
        );

        return $this->preference($workspaceId, $userId);
    }

    /** @return array<string, string> user id => email, for those who get the digest */
    public function recipients(string $workspaceId): array
    {
        $chosen = DigestPreference::query()->pluck('enabled', 'user_id')->all();
        $ids = [];
        foreach ($this->members->all($workspaceId) as $userId => $access) {
            $on = array_key_exists($userId, $chosen) ? (bool) $chosen[$userId] : in_array($access->role, ['owner', 'admin'], true);
            if ($on && $this->permissions->allows($access->grants, self::PERMISSION)) {
                $ids[] = (string) $userId;
            }
        }
        if ($ids === []) {
            return [];
        }

        return Catalog::table('users')->whereIn('id', $ids)->whereNotNull('email_verified_at')->pluck('email', 'id')
            ->map(fn (mixed $e): string => (string) $e)->all();
    }

    /**
     * Yesterday's numbers (the workspace's day).
     *
     * @return array<string, mixed>
     */
    public function numbers(string $workspaceId, string $day): array
    {
        ['timezone' => $tz, 'currency' => $currency] = $this->locale->get($workspaceId);
        $range = ReportRange::of($day, $day, $tz);
        $orders = $this->orders->periods(['day' => [$range->fromUtc, $range->toUtc]], $currency)['day'];
        $o = $orders['orders'];
        $decided = $o['confirmed'] + $o['cancelled'];

        return [
            'day' => $day,
            'currency' => $currency,
            'orders' => $o,
            'confirmation_rate' => $decided > 0 ? round($o['confirmed'] / $decided, 4) : null,
            'revenue' => $orders['revenue'],
            'conversations' => $this->conversations->periodStats($range->fromUtc, $range->toUtc),
            'now' => $this->conversations->nowCounts(),
            'message_costs' => $this->costs->total($workspaceId, $day, $day),
        ];
    }

    /**
     * Sends the digest of $day to everyone who gets it and hasn't yet; records the day as done. Returns how many were
     * sent now.
     */
    public function send(string $workspaceId, string $day): int
    {
        $numbers = $this->numbers($workspaceId, $day);
        $quiet = $numbers['orders']['placed'] === 0 && $numbers['conversations']['started'] === 0 && $numbers['message_costs']['messages'] === 0;
        $recipients = $quiet ? [] : $this->recipients($workspaceId);
        $name = (string) Catalog::table('workspaces')->where('id', $workspaceId)->value('name');

        return DB::transaction(function () use ($workspaceId, $day, $recipients, $numbers, $name): int {
            $sent = 0;
            foreach ($recipients as $userId => $email) {
                $fresh = DB::table('analytics_digest_sends')->insertOrIgnore(['workspace_id' => $workspaceId, 'day' => $day, 'user_id' => $userId, 'created_at' => now()]);
                if ($fresh > 0) {
                    Notification::route('mail', $email)->notify(new DailyDigestNotice($name, $numbers, self::unsubscribeQuery($workspaceId, (string) $userId), $this->dashboardUrl()));
                    $sent++;
                }
            }
            DB::table('analytics_digest_runs')->upsert([['workspace_id' => $workspaceId, 'day' => $day, 'recipients' => $sent, 'created_at' => now()]],
                ['workspace_id', 'day'], ['recipients' => DB::raw('analytics_digest_runs.recipients + excluded.recipients')]);

            return $sent;
        });
    }

    /** The day before today in the zone. */
    public static function yesterday(string $timezone): string
    {
        return CarbonImmutable::now($timezone)->subDay()->toDateString();
    }

    public static function hour(): int
    {
        $h = config('analytics.digest_hour');

        return is_numeric($h) ? max(0, min(23, (int) $h)) : 9;
    }

    /**
     * The signed query of the unsubscribe call (relative signature: path and query), which the email's link carries to
     * the web app's page and the one-click header carries to the API. Never expires: a digest's link keeps working.
     */
    public static function unsubscribeQuery(string $workspaceId, string $userId): string
    {
        $url = URL::signedRoute('analytics.digest.unsubscribe', ['u' => $userId, 'w' => $workspaceId], absolute: false);

        return (string) parse_url($url, PHP_URL_QUERY);
    }

    private function dashboardUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/reports';
    }
}
