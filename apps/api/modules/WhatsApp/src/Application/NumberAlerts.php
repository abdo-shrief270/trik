<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\WhatsApp\Infrastructure\Models\NumberAlert;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Notifications\NumberAlertNotice;
use Modules\Workspaces\Application\MailRecipients;
use Modules\Workspaces\Application\WorkspaceDirectory;
use Modules\Workspaces\Application\WorkspaceLocale;
use Throwable;

/**
 * Raises a number health alert (#54): kept in the workspace (the health panel and the numbers list show it), pushed in
 * real time on `inbox:{workspace}` (`whatsapp.number_alert`), and emailed to the workspace's owners (queued, after
 * commit). Inside the workspace. Each member can dismiss an alert for themselves (`dismiss()`,
 * whatsapp_number_alert_dismissals): the panel marks it `dismissed` and the numbers list stops counting it for them.
 */
final class NumberAlerts
{
    public const array KINDS = ['tier_limit_near', 'quality_dropped', 'number_flagged', 'number_restricted', 'name_declined'];

    public function __construct(
        private readonly WorkspaceDirectory $workspaces,
        private readonly WorkspaceLocale $locale,
        private readonly MailRecipients $recipients,
    ) {}

    /** @param array<string, mixed> $data */
    public function raise(WhatsAppNumber $number, string $kind, array $data = []): NumberAlert
    {
        $alert = NumberAlert::query()->create(['number_id' => $number->id, 'kind' => $kind, 'data' => $data]);
        $workspaceId = $number->workspace_id;
        $label = $number->label ?? $number->display_phone_number ?? $number->external_id;

        DB::afterCommit(static function () use ($workspaceId, $number, $kind): void {
            try {
                app(Realtime::class)->publish([['channel' => 'inbox:'.$workspaceId, 'data' => ['type' => 'whatsapp.number_alert', 'number_id' => $number->id, 'kind' => $kind]]]);
            } catch (Throwable $e) {
                report($e);
            }
        });

        // the workspace's name and owners come from the module that owns them, not its tables
        $name = (string) $this->workspaces->name($workspaceId);
        $url = rtrim((string) config('app.frontend_url'), '/').'/settings/whatsapp?number='.$number->id;
        // app(): the daily limit's service is only needed here, and it reads the number's stored tier
        $limit = app(DailyBroadcastLimit::class)->tierLimit($number->id);
        $timezone = $this->locale->timezone($workspaceId);
        foreach ($this->recipients->of($workspaceId, $this->workspaces->ownerEmails($workspaceId)) as $to) {
            $notice = new NumberAlertNotice($kind, $name, (string) $label, $url, $data);
            $notice->phone = (string) $number->display_phone_number;
            $notice->limit = $limit;
            $notice->at = now()->toIso8601String();
            $notice->timezone = $timezone;
            Notification::route('mail', $to->email)->notify($notice->to($to->name, $to->locale));
        }

        return $alert;
    }

    /** True when the number had this alert within the last $hours (one tier alert a day, not one an hour). */
    public function recent(string $numberId, string $kind, int $hours): bool
    {
        return NumberAlert::query()->where('number_id', $numberId)->where('kind', $kind)->where('created_at', '>', now()->subHours($hours))->exists();
    }

    /**
     * Hides an alert for one person (stored server-side, so every device of theirs agrees); the others still see it.
     * Dismissing twice is the same as once. Inside the workspace; the caller checked the alert is the number's.
     */
    public function dismiss(NumberAlert $alert, string $userId): void
    {
        DB::table('whatsapp_number_alert_dismissals')->insertOrIgnore([
            'workspace_id' => $alert->workspace_id, 'alert_id' => $alert->id, 'user_id' => $userId, 'dismissed_at' => now(),
        ]);
    }

    /**
     * Which of these alerts the person dismissed.
     *
     * @param  list<string>  $alertIds
     * @return array<string, true> alert id => true
     */
    public function dismissedBy(string $userId, array $alertIds): array
    {
        if ($alertIds === []) {
            return [];
        }

        return array_fill_keys(DB::table('whatsapp_number_alert_dismissals')->where('user_id', $userId)->whereIn('alert_id', $alertIds)
            ->pluck('alert_id')->map(fn (mixed $id): string => (string) $id)->all(), true);
    }
}
