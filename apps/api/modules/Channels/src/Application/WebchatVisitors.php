<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Tells a website chat visitor that the team has read what they wrote (A15's "Seen"), on their own channel only. */
final class WebchatVisitors
{
    public function __construct(private readonly TenantContext $tenant, private readonly Realtime $realtime) {}

    /** The team opened the conversation: everything the visitor wrote so far is seen. After commit, best effort. */
    public function seen(string $identityId): void
    {
        $ws = $this->tenant->require();
        $visitor = DB::table('channels_identities')->where('workspace_id', $ws)->where('id', $identityId)->where('channel', 'webchat')->value('external_id');
        $last = $visitor === null ? null : DB::table('channels_messages')->where('workspace_id', $ws)->where('identity_id', $identityId)->where('direction', 'in')
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');
        if ($last === null) {
            return;
        }
        $message = [['channel' => Webchat::channel((string) $visitor), 'data' => ['type' => 'messages.seen', 'seen_up_to' => (string) $last]]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }
}
