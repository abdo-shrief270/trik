<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Workspaces\Http\Controllers\InvitationController;
use Modules\Workspaces\Http\Controllers\JoinController;
use Modules\Workspaces\Http\Controllers\MemberController;
use Modules\Workspaces\Http\Controllers\OrganizationController;
use Modules\Workspaces\Http\Controllers\OrganizationMemberController;
use Modules\Workspaces\Http\Controllers\OrganizationTransferController;
use Modules\Workspaces\Http\Controllers\OrganizationWorkspaceMemberController;
use Modules\Workspaces\Http\Controllers\PermissionController;
use Modules\Workspaces\Http\Controllers\RoleController;
use Modules\Workspaces\Http\Controllers\WorkspaceAuditController;
use Modules\Workspaces\Http\Controllers\WorkspaceController;
use Modules\Workspaces\Http\Controllers\WorkspaceFeatureController;
use Modules\Workspaces\Http\Controllers\WorkspaceSettingsController;

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::post('workspaces', [WorkspaceController::class, 'store'])->name('workspaces.store');
    Route::get('organizations', [WorkspaceController::class, 'organizations'])->name('workspaces.organizations');

    Route::middleware('workspace')->prefix('workspace')->name('workspaces.')->group(function (): void {
        Route::get('/', [WorkspaceController::class, 'current'])->name('current');
        Route::get('settings', [WorkspaceSettingsController::class, 'show'])->name('settings.show');
        Route::patch('settings', [WorkspaceSettingsController::class, 'update'])->middleware('can:workspace.workspace.update')->name('settings.update');
        Route::get('permissions', [PermissionController::class, 'mine'])->name('permissions.mine');
        Route::get('permissions/catalog', [PermissionController::class, 'catalog'])->name('permissions.catalog');
        Route::get('features', [WorkspaceFeatureController::class, 'index'])->name('features.index');
        // feature flags v2: the person's marks (any member), "ask the owner" (an email, once a week per person and
        // feature) and the owner's "hide from my team" (display only)
        Route::post('features/{feature}/seen', [WorkspaceFeatureController::class, 'seen'])->where('feature', '[a-z_]{1,40}')->name('features.seen');
        Route::post('features/{feature}/notify', [WorkspaceFeatureController::class, 'notify'])->where('feature', '[a-z_]{1,40}')->name('features.notify');
        Route::post('features/{feature}/upgrade-request', [WorkspaceFeatureController::class, 'askOwner'])
            ->middleware(['verified.email', 'idempotency:required'])->where('feature', '[a-z_]{1,40}')->name('features.upgrade-request');
        Route::put('features/{feature}/team-visibility', [WorkspaceFeatureController::class, 'visibility'])
            ->middleware('can:workspace.workspace.update')->where('feature', '[a-z_]{1,40}')->name('features.team-visibility');

        Route::get('members', [MemberController::class, 'index'])->middleware('can:workspace.members.view')->name('members.index');
        Route::patch('members/{user}', [MemberController::class, 'update'])->middleware('can:workspace.members.manage')->whereUuid('user')->name('members.update');
        Route::delete('members/{user}', [MemberController::class, 'destroy'])->whereUuid('user')->name('members.destroy');

        Route::get('invitations', [InvitationController::class, 'index'])->middleware('can:workspace.members.view')->name('invitations.index');
        // sending mail from trik.chat: a verified sender, few per hour, and the open-invitation cap (Invitations). The limit has a name: without one it
        // shares a counter with every other unnamed limit of this person, and would make that counter last an hour
        Route::post('invitations', [InvitationController::class, 'store'])
            ->middleware(['can:workspace.members.manage', 'verified.email', 'throttle:20,60,invitations', 'idempotency:required'])->name('invitations.store');
        Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])
            ->middleware('can:workspace.members.manage')->whereUuid('invitation')->name('invitations.destroy');

        Route::get('audit', [WorkspaceAuditController::class, 'index'])->middleware('can:workspace.audit.view')->name('audit.index');
        Route::get('audit/actions', [WorkspaceAuditController::class, 'actions'])->middleware('can:workspace.audit.view')->name('audit.actions');

        Route::get('roles', [RoleController::class, 'index'])->middleware('can:workspace.members.view')->name('roles.index');
        Route::middleware('can:workspace.roles.manage')->group(function (): void {
            Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
            Route::patch('roles/{role}', [RoleController::class, 'update'])->whereUuid('role')->name('roles.update');
            Route::delete('roles/{role}', [RoleController::class, 'destroy'])->whereUuid('role')->name('roles.destroy');
        });
    });
});

// The invitation link: public preview (the token is the secret), joining needs a signed-in account.
Route::prefix('invitations/{token}')->where(['token' => '[A-Za-z0-9_-]{43}'])->name('workspaces.join.')->group(function (): void {
    Route::get('/', [JoinController::class, 'show'])->middleware('throttle:30,1')->name('show');
    Route::post('accept', [JoinController::class, 'accept'])->middleware(['auth:sanctum', 'throttle:10,1'])->name('accept');
});

Route::middleware(['auth:sanctum', 'organization'])->prefix('organization')->name('organizations.')->group(function (): void {
    Route::get('/', [OrganizationController::class, 'show'])->middleware('can:organization.settings.view')->name('show');
    Route::patch('/', [OrganizationController::class, 'update'])->middleware('can:organization.settings.update')->name('update');
    Route::get('audit', [OrganizationController::class, 'audit'])->middleware('can:organization.audit.view')->name('audit');
    Route::get('audit/actions', [OrganizationController::class, 'auditActions'])->middleware('can:organization.audit.view')->name('audit.actions');
    Route::get('workspaces', [OrganizationController::class, 'workspaces'])->middleware('can:organization.workspaces.view')->name('workspaces');

    Route::get('members', [OrganizationMemberController::class, 'index'])->middleware('can:organization.members.view')->name('members.index');
    Route::patch('members/{user}', [OrganizationMemberController::class, 'update'])->middleware('can:organization.members.manage')->whereUuid('user')->name('members.update');
    Route::delete('members/{user}', [OrganizationMemberController::class, 'destroy'])->whereUuid('user')->name('members.destroy');

    // moving a workspace to another organization (#373): both organizations' owners
    Route::middleware('can:organization.workspaces.transfer')->group(function (): void {
        Route::post('workspaces/{workspace}/transfer', [OrganizationTransferController::class, 'store'])->whereUuid('workspace')->middleware('idempotency:required')->name('transfers.store');
        Route::get('transfers', [OrganizationTransferController::class, 'index'])->name('transfers.index');
        Route::post('transfers/{transfer}/accept', [OrganizationTransferController::class, 'accept'])->whereUuid('transfer')->name('transfers.accept');
        Route::delete('transfers/{transfer}', [OrganizationTransferController::class, 'destroy'])->whereUuid('transfer')->name('transfers.destroy');
    });

    Route::prefix('workspaces/{workspace}/members')->whereUuid('workspace')->middleware('can:organization.workspace_members.manage')->name('workspace_members.')->group(function (): void {
        Route::get('/', [OrganizationWorkspaceMemberController::class, 'index'])->name('index');
        Route::post('/', [OrganizationWorkspaceMemberController::class, 'store'])->name('store');
        Route::patch('{user}', [OrganizationWorkspaceMemberController::class, 'update'])->whereUuid('user')->name('update');
        Route::delete('{user}', [OrganizationWorkspaceMemberController::class, 'destroy'])->whereUuid('user')->name('destroy');
    });
});
