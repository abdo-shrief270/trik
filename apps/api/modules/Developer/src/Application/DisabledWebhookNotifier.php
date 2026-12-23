<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Sharding\Catalog;
use App\Support\Webhooks\UrlForLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Developer\Infrastructure\Models\WebhookDelivery;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;
use Modules\Developer\Infrastructure\Notifications\WebhookDisabledNotice;
use Modules\Workspaces\Application\MailRecipients;
use Modules\Workspaces\Application\WorkspaceLocale;

/** Tells the workspace's owners that a webhook was switched off after failing for days (#285): one queued email each. */
final class DisabledWebhookNotifier
{
    /** Undelivered events are counted up to this many: enough to say, without scanning a busy shop's whole log. */
    private const int COUNT_MAX = 10_000;

    public function __construct(private readonly MailRecipients $recipients, private readonly WorkspaceLocale $locale) {}

    /** @param int|null $status the last answer's HTTP status; null when the receiver didn't answer */
    public function tell(WebhookSubscription $sub, ?int $status = null): void
    {
        $name = (string) Catalog::table('workspaces')->where('id', $sub->workspace_id)->value('name');
        $emails = Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.workspace_id', $sub->workspace_id)->where('m.role', 'owner')->pluck('u.email')->all();
        $url = rtrim((string) config('app.frontend_url'), '/').'/settings/developers';
        $since = $sub->failing_since ?? now();
        $missed = DB::query()->fromSub(
            WebhookDelivery::query()->toBase()->selectRaw('1')->where('subscription_id', $sub->id)->where('status', '!=', 'delivered')->where('created_at', '>=', $since)->limit(self::COUNT_MAX + 1), 'm',
        )->count();
        $timezone = $this->locale->timezone($sub->workspace_id);
        foreach ($this->recipients->of($sub->workspace_id, $emails) as $to) {
            $notice = new WebhookDisabledNotice($name, UrlForLog::of($sub->url), $sub->consecutive_failures, $url);
            $notice->failingSince = $since->toIso8601String();
            $notice->status = $status;
            $notice->missed = min($missed, self::COUNT_MAX);
            $notice->missedCapped = $missed > self::COUNT_MAX;
            $notice->timezone = $timezone;
            Notification::route('mail', $to->email)->notify($notice->to($to->name, $to->locale));
        }
    }
}
