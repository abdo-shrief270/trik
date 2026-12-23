<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Modules\Billing\Infrastructure\Notifications\BillingNotice;
use Modules\Workspaces\Application\MailRecipients;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Who hears about billing: the workspace's owners, one email each (owners never see each other's address), plus the
 * organization's billing contact for money matters (invoices and payments). Queued, after commit.
 */
final class BillingNotifier
{
    public function __construct(
        private readonly BillingContacts $contacts,
        private readonly MailRecipients $recipients,
        private readonly WorkspaceLocale $locale,
    ) {}

    /**
     * @param  'trial_ending'|'trial_ended'|'payment_failed'|'payment_received'|'invoice_due'|'export_ready'|'plan_change_kept'  $kind
     * @param  array<string, string|int>  $data
     */
    public function tell(string $workspaceId, string $kind, array $data = [], ?string $onlyUser = null): void
    {
        $name = (string) Catalog::table('workspaces')->where('id', $workspaceId)->value('name');
        $emails = $onlyUser !== null
            ? Catalog::table('users')->where('id', $onlyUser)->pluck('email')->all()
            : Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.workspace_id', $workspaceId)->where('m.role', 'owner')->pluck('u.email')->all();
        if (in_array($kind, ['payment_failed', 'payment_received', 'invoice_due'], true)) {
            $contact = $this->contacts->forWorkspace($workspaceId)['email'] ?? null;
            if (is_string($contact)) {
                $emails[] = $contact;
            }
        }
        $url = rtrim((string) config('app.frontend_url'), '/').'/settings/billing'.($kind === 'export_ready' && isset($data['export']) ? '?export='.$data['export'] : '');

        $data['timezone'] = $this->locale->timezone($workspaceId);
        foreach ($this->recipients->of($workspaceId, $emails) as $to) {
            Notification::route('mail', $to->email)->notify((new BillingNotice($kind, $name, $url, $data))->to($to->name, $to->locale));
        }
    }
}
