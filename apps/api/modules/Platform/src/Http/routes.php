<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Platform\Http\Controllers\AccountsController;
use Modules\Platform\Http\Controllers\AnnouncementsController;
use Modules\Platform\Http\Controllers\AuditController;
use Modules\Platform\Http\Controllers\DeletionsController;
use Modules\Platform\Http\Controllers\FeaturesController;
use Modules\Platform\Http\Controllers\HealthController;
use Modules\Platform\Http\Controllers\HqRealtimeTokenController;
use Modules\Platform\Http\Controllers\LabController;
use Modules\Platform\Http\Controllers\LimitsController;
use Modules\Platform\Http\Controllers\SessionController;
use Modules\Platform\Http\Controllers\SiteVisitsController;
use Modules\Platform\Http\Controllers\StartShopController;
use Modules\Platform\Http\Controllers\StatusController;
use Modules\Platform\Http\Controllers\SupportAccessController;
use Modules\Platform\Http\Controllers\WhatsNewController;

/*
 * Platform administration (ADR 0013), under /v1/admin. No auth:sanctum here: `platform` resolves the admin token
 * itself, so anyone who isn't staff (signed out included) gets 404. Admin tokens work nowhere else (see
 * PlatformServiceProvider), and normal tokens don't work here.
 */
Route::prefix('admin')->name('platform.')->group(function (): void {
    // sign-in: through Cloudflare Access, every failure the same 422
    // (a named limiter: unnamed throttles share one counter per IP with every other route)
    Route::post('session', [SessionController::class, 'store'])->middleware('throttle:platform-sign-in')->name('session.store');

    // No throttle middleware here: Laravel runs throttles before `platform`, so a stranger would see 429 instead of
    // 404. `platform` limits staff itself, after it knows who they are (wrong step-up codes: TwoFactor's own limit).
    Route::middleware(['platform', 'platform.audit'])->group(function (): void {
        Route::get('me', [SessionController::class, 'me'])->name('me');
        Route::delete('session', [SessionController::class, 'destroy'])->name('session.destroy');
        Route::post('step-up', [SessionController::class, 'stepUp'])->name('step-up');
        // live updates: the channels of what this role can see
        Route::post('realtime/token', HqRealtimeTokenController::class)->name('realtime.token');

        // viewing (A1: #419, #420) and feature flags (#422): metadata only
        Route::get('overview', [AccountsController::class, 'overview'])->middleware('can:platform.workspaces.view')->name('overview');
        // which reel or post brings people from the marketing site to its WhatsApp button (#177): totals only
        Route::get('site-visits', [SiteVisitsController::class, 'index'])->middleware('can:platform.workspaces.view')->name('site-visits');
        Route::get('workspaces', [AccountsController::class, 'workspaces'])->middleware('can:platform.workspaces.view')->name('workspaces.index');
        Route::get('workspaces/{workspace}', [AccountsController::class, 'workspace'])->middleware('can:platform.workspaces.view')->name('workspaces.show');
        Route::get('workspaces/{workspace}/timeline', [AccountsController::class, 'timeline'])->middleware('can:platform.workspaces.view')->name('workspaces.timeline');
        // the workspace's Audit and Support tabs (ui-refresh H27, H28): staff and team actions merged; access history
        Route::get('workspaces/{workspace}/audit', [AccountsController::class, 'audit'])->middleware('can:platform.workspaces.view')->name('workspaces.audit');
        Route::get('workspaces/{workspace}/support-access', [SupportAccessController::class, 'history'])->middleware('can:platform.workspaces.view')->name('workspaces.support-access');
        Route::get('workspaces/{workspace}/diagnostics', [AccountsController::class, 'diagnostics'])->middleware('can:platform.diagnostics.view')->name('workspaces.diagnostics');
        // the workspace's API keys and webhooks (#286): prefixes, scopes, usage, webhook hosts; never a secret
        Route::get('workspaces/{workspace}/developer', [AccountsController::class, 'developer'])->middleware('can:platform.diagnostics.view')->name('workspaces.developer');
        Route::get('workspaces/{workspace}/features', [AccountsController::class, 'features'])->middleware('can:platform.workspaces.view')->name('workspaces.features.index');
        Route::put('workspaces/{workspace}/features/{feature}', [AccountsController::class, 'setFeature'])
            ->middleware(['can:platform.flags.manage', 'platform.step-up'])->where('feature', '[a-z_]{1,40}')->name('workspaces.features.update');
        // everything a new shop starts with, in one go (StarterSet), and what it still has to do
        Route::get('workspaces/{workspace}/start', [StartShopController::class, 'show'])->middleware('can:platform.workspaces.view')->name('workspaces.start.show');
        Route::post('workspaces/{workspace}/start', [StartShopController::class, 'start'])->middleware(['can:platform.flags.manage', 'platform.step-up'])->name('workspaces.start.store');
        // feature flags v2 (FLAGS.md): who gets each feature, app-wide. Reads for anyone who may view workspaces; changes
        // need platform.flags.manage, a reason and a fresh code (a pick too, like an override); the plan matrix is the owner's (plans)
        Route::get('features', [FeaturesController::class, 'index'])->middleware('can:platform.workspaces.view')->name('features.index');
        Route::get('features/releases', [FeaturesController::class, 'releases'])->middleware('can:platform.workspaces.view')->name('features.releases');
        Route::post('features/releases/pause', [FeaturesController::class, 'pauseReleases'])->middleware(['can:platform.flags.manage', 'platform.step-up'])->name('features.releases.pause');
        Route::post('features/releases/resume', [FeaturesController::class, 'resumeReleases'])->middleware(['can:platform.flags.manage', 'platform.step-up'])->name('features.releases.resume');
        Route::get('features/plans', [FeaturesController::class, 'plans'])->middleware('can:platform.workspaces.view')->name('features.plans');
        Route::post('features/plans/preview', [FeaturesController::class, 'previewPlans'])->middleware('can:platform.plans.manage')->name('features.plans.preview');
        Route::put('features/plans', [FeaturesController::class, 'updatePlans'])->middleware(['can:platform.plans.manage', 'platform.step-up'])->name('features.plans.update');
        Route::get('features/{feature}', [FeaturesController::class, 'show'])->middleware('can:platform.workspaces.view')->where('feature', '[a-z_]{1,40}')->name('features.show');
        Route::post('features/{feature}/preview', [FeaturesController::class, 'preview'])->middleware('can:platform.flags.manage')->where('feature', '[a-z_]{1,40}')->name('features.preview');
        Route::patch('features/{feature}', [FeaturesController::class, 'update'])->middleware(['can:platform.flags.manage', 'platform.step-up'])->where('feature', '[a-z_]{1,40}')->name('features.update');
        Route::put('features/{feature}/picks/{workspace}', [FeaturesController::class, 'pick'])->middleware(['can:platform.flags.manage', 'platform.step-up'])->where('feature', '[a-z_]{1,40}')->name('features.picks.store');
        Route::delete('features/{feature}/picks/{workspace}', [FeaturesController::class, 'unpick'])->middleware(['can:platform.flags.manage', 'platform.step-up'])->where('feature', '[a-z_]{1,40}')->name('features.picks.destroy');
        foreach (['pause', 'resume', 'rollback', 'emergency-off', 'emergency-lift'] as $action) {
            Route::post("features/{feature}/{$action}", [FeaturesController::class, 'action'])->defaults('action', $action)
                ->middleware(['can:platform.flags.manage', 'platform.step-up'])->where('feature', '[a-z_]{1,40}')->name("features.{$action}");
        }
        Route::patch('features/{feature}/changes/{change}', [FeaturesController::class, 'reschedule'])->middleware(['can:platform.flags.manage', 'platform.step-up'])->where('feature', '[a-z_]{1,40}')->name('features.changes.update');
        Route::delete('features/{feature}/changes/{change}', [FeaturesController::class, 'cancel'])->middleware(['can:platform.flags.manage', 'platform.step-up'])->where('feature', '[a-z_]{1,40}')->name('features.changes.destroy');
        // control (#423, #424): a reason, a fresh code, audited
        // (one literal route per action: routes are keyed by method and path, so "{action}" twice would overwrite)
        foreach (['suspend', 'reactivate'] as $action) {
            Route::post("workspaces/{workspace}/{$action}", [AccountsController::class, 'workspaceAction'])->defaults('action', $action)
                ->middleware(['can:platform.accounts.suspend', 'platform.step-up'])->name("workspaces.{$action}");
            Route::post("users/{user}/{$action}", [AccountsController::class, 'userAction'])->defaults('action', $action)
                ->middleware(['can:platform.accounts.suspend', 'platform.step-up'])->name("users.{$action}");
        }
        foreach (['numbers', 'stores'] as $kind) {
            Route::post("workspaces/{workspace}/{$kind}/{id}/disconnect", [AccountsController::class, 'disconnect'])->defaults('kind', $kind)
                ->middleware(['can:platform.accounts.manage', 'platform.step-up'])->name("workspaces.{$kind}.disconnect");
        }
        foreach (['revoke-sessions', 'resend-verification', 'reset-two-factor', 'change-email', 'unlock'] as $action) {
            Route::post("users/{user}/{$action}", [AccountsController::class, 'userAction'])->defaults('action', $action)
                ->middleware(['can:platform.accounts.manage', 'platform.step-up'])->name("users.{$action}");
        }
        // per-account limit overrides (#424): PUT {value: null} clears one; above the ceiling is checked in LimitOverrides
        Route::get('workspaces/{workspace}/limits', [LimitsController::class, 'workspace'])->middleware('can:platform.workspaces.view')->name('workspaces.limits.index');
        Route::put('workspaces/{workspace}/limits/{key}', [LimitsController::class, 'updateWorkspace'])
            ->middleware(['can:platform.accounts.manage', 'platform.step-up'])->where('key', '[a-z_]{1,60}')->name('workspaces.limits.update');
        Route::get('organizations/{organization}/limits', [LimitsController::class, 'organization'])->middleware('can:platform.workspaces.view')->name('organizations.limits.index');
        Route::put('organizations/{organization}/limits/{key}', [LimitsController::class, 'updateOrganization'])
            ->middleware(['can:platform.accounts.manage', 'platform.step-up'])->where('key', '[a-z_]{1,60}')->name('organizations.limits.update');
        // support access requests (#428) and internal notes (#429)
        Route::post('workspaces/{workspace}/support-access/request', [SupportAccessController::class, 'ask'])
            ->middleware('can:platform.support.session')->name('support-access.ask');
        Route::get('notes', [SupportAccessController::class, 'notes'])->middleware('can:platform.notes.write')->name('notes.index');
        Route::post('notes', [SupportAccessController::class, 'addNote'])->middleware('can:platform.notes.write')->name('notes.store');

        // the public status page's incidents and maintenance (#440)
        Route::get('status/incidents', [StatusController::class, 'index'])->middleware('can:platform.maintenance.manage')->name('status.incidents.index');
        Route::post('status/incidents', [StatusController::class, 'store'])
            ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('status.incidents.store');
        Route::post('status/incidents/{incident}/updates', [StatusController::class, 'update'])
            ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('status.incidents.update');

        // announcements and maintenance mode (#434)
        Route::get('announcements', [AnnouncementsController::class, 'index'])->middleware('can:platform.maintenance.manage')->name('announcements.index');
        Route::post('announcements', [AnnouncementsController::class, 'store'])
            ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('announcements.store');
        Route::post('announcements/{announcement}/end', [AnnouncementsController::class, 'end'])
            ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('announcements.end');
        // what's new for sellers (ui-refresh A11)
        Route::get('whats-new', [WhatsNewController::class, 'index'])->middleware('can:platform.maintenance.manage')->name('whats-new.index');
        Route::post('whats-new', [WhatsNewController::class, 'store'])
            ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('whats-new.store');
        Route::post('whats-new/{entry}/withdraw', [WhatsNewController::class, 'withdraw'])
            ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('whats-new.withdraw');
        Route::get('maintenance', [AnnouncementsController::class, 'maintenance'])->middleware('can:platform.maintenance.manage')->name('maintenance.show');
        Route::put('maintenance', [AnnouncementsController::class, 'setMaintenance'])
            ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('maintenance.update');

        // system health, failed jobs, webhook replay (#425)
        Route::get('health', [HealthController::class, 'show'])->middleware('can:platform.maintenance.manage')->name('health');
        Route::get('operations', [HealthController::class, 'operations'])->middleware('can:platform.maintenance.manage')->name('operations');
        Route::get('failed-jobs', [HealthController::class, 'failedJobs'])->middleware('can:platform.maintenance.manage')->name('failed-jobs.index');
        foreach (['retry', 'forget'] as $action) {
            Route::post("failed-jobs/{$action}", [HealthController::class, 'failedJobsAction'])->defaults('action', $action)
                ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name("failed-jobs.{$action}");
        }
        Route::post('workspaces/{workspace}/webhooks/replay', [HealthController::class, 'replay'])
            ->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('webhooks.replay');

        // deleting a workspace (#427): two staff, 24 hours
        Route::get('deletions', [DeletionsController::class, 'index'])->middleware('can:platform.deletions.request')->name('deletions.index');
        Route::get('deletions/{deletion}/impact', [DeletionsController::class, 'impact'])->middleware('can:platform.deletions.request')->name('deletions.impact');
        Route::post('workspaces/{workspace}/deletion', [DeletionsController::class, 'store'])
            ->middleware(['can:platform.deletions.request', 'platform.step-up'])->name('deletions.store');
        Route::post('deletions/{deletion}/approve', [DeletionsController::class, 'approve'])
            ->middleware(['can:platform.deletions.approve', 'platform.step-up'])->name('deletions.approve');
        Route::post('deletions/{deletion}/cancel', [DeletionsController::class, 'cancel'])
            ->middleware(['can:platform.deletions.request', 'platform.step-up'])->name('deletions.cancel');

        Route::get('users', [AccountsController::class, 'users'])->middleware('can:platform.users.view')->name('users.index');
        Route::get('users/{user}', [AccountsController::class, 'user'])->middleware('can:platform.users.view')->name('users.show');
        // one user's security changes (#515): support staff can't read the full audit log
        Route::get('users/{user}/audit', [AuditController::class, 'user'])->middleware('can:platform.users.audit')->name('users.audit');

        Route::get('audit', [AuditController::class, 'index'])->middleware('can:platform.audit.view')->name('audit.index');
        // the same filters as CSV (ui-refresh H19): a fresh code, and the export is itself audited
        Route::get('audit/export', [AuditController::class, 'export'])->middleware(['can:platform.audit.view', 'platform.step-up'])->name('audit.export');
        Route::get('staff', [AuditController::class, 'staff'])->middleware('can:platform.staff.view')->name('staff.index');
        // what each role may do, from the role map in code (ui-refresh H18)
        Route::get('staff/roles', [AuditController::class, 'roles'])->middleware('can:platform.staff.view')->name('staff.roles');

        // System Lab (ADR 0014): synthetic webhooks into sandbox workspaces, traced through the pipeline
        Route::middleware('can:platform.lab.run')->prefix('lab')->name('lab.')->group(function (): void {
            Route::get('scenarios', [LabController::class, 'scenarios'])->name('scenarios');
            Route::get('environments', [LabController::class, 'environments'])->name('environments.index');
            Route::post('environments', [LabController::class, 'createEnvironment'])->name('environments.store');
            Route::delete('environments/{environment}', [LabController::class, 'deleteEnvironment'])->middleware('platform.step-up')->whereUuid('environment')->name('environments.destroy');
            Route::get('runs', [LabController::class, 'runs'])->name('runs.index');
            Route::post('runs', [LabController::class, 'run'])->name('runs.store');
            Route::get('runs/{run}', [LabController::class, 'showRun'])->whereUuid('run')->name('runs.show');
            Route::get('journeys', [LabController::class, 'journeys'])->name('journeys');
            Route::get('checks', [LabController::class, 'checks'])->name('checks.index');
            Route::post('checks', [LabController::class, 'startCheck'])->name('checks.store');
            Route::get('checks/{check}', [LabController::class, 'showCheck'])->whereUuid('check')->name('checks.show');
            // load runs (#439): starting one also needs maintenance rights and a fresh code; anyone in the Lab can stop one
            Route::get('loads', [LabController::class, 'loads'])->name('loads.index');
            Route::post('loads', [LabController::class, 'startLoad'])->middleware(['can:platform.maintenance.manage', 'platform.step-up'])->name('loads.store');
            Route::get('loads/{load}', [LabController::class, 'showLoad'])->whereUuid('load')->name('loads.show');
            Route::post('loads/{load}/stop', [LabController::class, 'stopLoad'])->whereUuid('load')->name('loads.stop');
        });
    });
});

// What a signed-in seller sees: running announcements for them, and whether maintenance mode is on (#434)
Route::get('announcements', [AnnouncementsController::class, 'mine'])->middleware('auth:sanctum')->name('platform.announcements.mine');

// What's new in the help menu, with an unread count (ui-refresh A11); opening it marks everything read
Route::get('whats-new', [WhatsNewController::class, 'mine'])->middleware('auth:sanctum')->name('platform.whats-new.mine');
Route::post('whats-new/seen', [WhatsNewController::class, 'seen'])->middleware('auth:sanctum')->name('platform.whats-new.seen');

// The public status page's data (#440, ADR 0014 §5): no sign-in; states and staff-written text only. Read by the status
// Worker every minute; cached 30 s.
Route::get('status', [StatusController::class, 'show'])->middleware('throttle:status')->name('platform.status');
// its history and one incident (ui-refresh C10, C11): the same rules, cached 60 s
Route::get('status/incidents', [StatusController::class, 'history'])->middleware('throttle:status')->name('platform.status.history');
Route::get('status/incidents/{incident}', [StatusController::class, 'incident'])->middleware('throttle:status')->name('platform.status.incident');

// The marketing site counts its own visits (#177). Its own limit instead of the app-wide one per address, which signing in
// shares: a mobile network puts many visitors behind one address.
Route::post('site/events', [SiteVisitsController::class, 'store'])->withoutMiddleware('throttle:api')->middleware('throttle:site-events')->name('platform.site-events');

// The seller lets Trik support see their workspace (A3, #428, ADR 0013 §6.1): Settings → Team
Route::middleware(['auth:sanctum', 'workspace', 'can:workspace.members.manage'])->prefix('workspace/support-access')->name('platform.support-access.')->group(function (): void {
    Route::get('/', [SupportAccessController::class, 'show'])->name('show');
    Route::post('/', [SupportAccessController::class, 'store'])->middleware('idempotency:required')->name('store');
    Route::delete('/', [SupportAccessController::class, 'destroy'])->name('destroy');
    Route::get('requests/{token}', [SupportAccessController::class, 'request'])->middleware('throttle:30,1')->name('request');
});
