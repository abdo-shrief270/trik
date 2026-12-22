<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\WhatsApp\Infrastructure\Models\NumberAlert;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Notifications\NumberAlertNotice;
use Modules\Workspaces\Application\WorkspaceDirectory;
use Throwable;

/**
 * Raises a number health alert (#54): kept in the workspace (the health panel and the numbers list show it), pushed in
 * real time on `inbox:{workspace}` (`whatsapp.number_alert`), and emailed to the workspace's owners (queued, after
 * commit). Inside the workspace.
 */
final class NumberAlerts
{
    public const array KINDS = ['tier_limit_near', 'quality_dropped', 'number_flagged', 'number_restricted', 'name_declined'];

    public function __construct(private readonly WorkspaceDirectory $workspaces) {}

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
        foreach ($this->workspaces->ownerEmails($workspaceId) as $email) {
            Notification::route('mail', $email)->notify(new NumberAlertNotice($kind, $name, (string) $label, $url, $data));
        }

        return $alert;
    }

    /** True when the number had this alert within the last $hours (one tier alert a day, not one an hour). */
    public function recent(string $numberId, string $kind, int $hours): bool
    {
        return NumberAlert::query()->where('number_id', $numberId)->where('kind', $kind)->where('created_at', '>', now()->subHours($hours))->exists();
    }
}
