<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Domain\AuditActions;
use Modules\Workspaces\Domain\WorkspaceRole;

/** The workspace audit log for the web screen (#87): filters and the action catalogue with labels. */
beforeEach(function (): void {
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
    $this->admin = teammate($this->ws, WorkspaceRole::Admin);
    $audit = app(AuditLog::class);

    Carbon::setTestNow('2026-12-01 10:00:00');
    $audit->workspace($this->ws, 'role.created', $this->owner['user']->id, data: ['name' => 'Ops']);
    Carbon::setTestNow('2026-12-05 10:00:00');
    $audit->workspace($this->ws, 'member.role_changed', $this->owner['user']->id, $this->admin['user']->id, ['from' => 'agent', 'to' => 'admin']);
    Carbon::setTestNow('2026-12-09 10:00:00');
    $audit->workspace($this->ws, 'member.removed', $this->admin['user']->id, $this->owner['user']->id);
    Carbon::setTestNow();
});

function workspaceAuditActionNames(array $rows): array
{
    return array_column($rows, 'action');
}

it('filters by person, action, group and dates', function (): void {
    $get = fn (string $q): array => inboxAs($this->owner['headers'])->getJson('/v1/workspace/audit?'.$q)->assertOk()->json('data');
    $owner = $this->owner['user']->id;

    // workspace.created is today's, from the sign-up
    expect(workspaceAuditActionNames($get('actor='.$owner)))->toBe(['workspace.created', 'member.role_changed', 'role.created'])
        ->and(workspaceAuditActionNames($get('action=member.removed')))->toBe(['member.removed'])
        ->and(workspaceAuditActionNames($get('action=member.*')))->toBe(['member.removed', 'member.role_changed'])
        ->and($get('action=membe_.*'))->toBe([]) // `_` is matched literally, not as like's any-character
        ->and(workspaceAuditActionNames($get('from=2026-12-04T00:00:00Z&to=2026-12-06T00:00:00Z')))->toBe(['member.role_changed'])
        ->and(workspaceAuditActionNames($get('from='.urlencode('2026-12-05T12:00:00+02:00').'&to=2026-12-10')))->toBe(['member.removed', 'member.role_changed'])
        ->and(workspaceAuditActionNames($get('actor='.$owner.'&action=role.*&to=2026-12-02')))->toBe(['role.created']);
});

it('pages through the filtered log with the same filters', function (): void {
    $first = inboxAs($this->owner['headers'])->getJson('/v1/workspace/audit?per_page=1&action=member.*')->assertOk();
    $second = inboxAs($this->owner['headers'])->getJson('/v1/workspace/audit?per_page=1&action=member.*&cursor='.$first->json('meta.next_cursor'))->assertOk();

    expect(workspaceAuditActionNames($first->json('data')))->toBe(['member.removed'])
        ->and(workspaceAuditActionNames($second->json('data')))->toBe(['member.role_changed'])
        ->and($second->json('meta.next_cursor'))->toBeNull();
});

it('refuses malformed filters', function (string $query): void {
    inboxAs($this->owner['headers'])->getJson('/v1/workspace/audit?'.$query)->assertUnprocessable();
})->with([
    'actor' => ['actor=nobody'],
    'action with SQL' => ['action='.urlencode("member.%' or 1=1 --")],
    'a bare wildcard' => ['action=*'],
    'a date' => ['from=yesterday-ish'],
    'the end before the start' => ['from=2026-12-05&to=2026-12-01'],
]);

it('lists the actions with labels in Arabic and English', function (): void {
    $actions = collect(inboxAs($this->owner['headers'])->getJson('/v1/workspace/audit/actions')->assertOk()->json('data'))->keyBy('action');

    expect($actions['member.role_changed'])->toBe(['action' => 'member.role_changed', 'group' => 'member', 'label' => ['ar' => 'تغيير دور عضو', 'en' => 'Member role changed']])
        ->and($actions)->toHaveCount(count(AuditActions::all()));
});

it('keeps the log and its catalogue to those allowed to read it', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/workspace/audit')->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/workspace/audit/actions')->assertForbidden();

    $other = ownerWithWorkspace('Other');
    // their own log, filtered by this workspace's people: nothing of this workspace
    expect(inboxAs($other['headers'])->getJson('/v1/workspace/audit?actor='.$this->owner['user']->id)->assertOk()->json('data'))->toBe([]);
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson('/v1/workspace/audit')->assertForbidden();
});

it('has a label for every action the code writes to the workspace log', function (): void {
    $written = [];
    foreach (File::allFiles(base_path('modules')) as $file) {
        if (! str_contains($file->getPathname(), '/src/') || $file->getExtension() !== 'php') {
            continue;
        }
        $code = $file->getContents();
        // ->workspace($ws, 'member.left', …) and the two-way choices ('member.left' : 'member.removed')
        preg_match_all("/->workspace\\([^;]*?'([a-z_]+\\.[a-z_]+)'(?:\\s*:\\s*'([a-z_]+\\.[a-z_]+)')?/s", $code, $m);
        // ->audit('contacts.contact_blocked', …) and ->audited('orders.export_requested', …): a module's own helper
        preg_match_all("/->audit(?:ed)?\\('([a-z_]+\\.[a-z_]+)'/", $code, $helper);
        $written = [...$written, ...$helper[1]];
        // ('orders.bulk_'.$action is completed below)
        $written = [...$written, ...array_filter([...$m[1], ...$m[2]], fn (string $a): bool => $a !== '' && ! str_ends_with($a, '_'))];
        // campaign.<action> (CampaignLifecycle) and orders.bulk_<action> (the board's bulk actions)
        if (str_contains($code, "'campaign.'.\$action")) {
            preg_match_all("/(?:lifecycle|this)->(?:move|record)\\(\\\$\\w+, (?:CampaignStatus::\\w+, )?'([a-z_]+)'/", implode('', array_map(fn ($f) => $f->getContents(), File::allFiles(dirname($file->getPathname())))), $c);
            $written = [...$written, ...array_map(fn (string $a): string => 'campaign.'.$a, $c[1])];
        }
    }
    foreach (['confirm', 'cancel', 'remind', 'call'] as $bulk) {
        $written[] = 'orders.bulk_'.$bulk;
    }

    $written = array_values(array_unique($written));
    expect($written)->toContain('campaign.started', 'campaign.failed', 'member.left', 'member.reinvited', 'support_access.granted', 'contacts.contact_blocked', 'orders.export_downloaded')
        ->and(array_values(array_filter($written, fn (string $a): bool => ! AuditActions::has($a))))->toBe([]);
});
