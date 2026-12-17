<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Sharding\Catalog;
use App\Support\Webhooks\UrlForLog;
use Illuminate\Support\Facades\Notification;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;
use Modules\Developer\Infrastructure\Notifications\WebhookDisabledNotice;

/** Tells the workspace's owners that a webhook was switched off after failing for days (#285): one queued email each. */
final class DisabledWebhookNotifier
{
    public function tell(WebhookSubscription $sub): void
    {
        $name = (string) Catalog::table('workspaces')->where('id', $sub->workspace_id)->value('name');
        $emails = Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.workspace_id', $sub->workspace_id)->where('m.role', 'owner')->pluck('u.email')->all();
        $url = rtrim((string) config('app.frontend_url'), '/').'/settings/developer';
        foreach (array_unique(array_map(fn (mixed $e): string => mb_strtolower((string) $e), $emails)) as $email) {
            Notification::route('mail', $email)->notify(new WebhookDisabledNotice($name, UrlForLog::of($sub->url), $sub->consecutive_failures, $url));
        }
    }
}
