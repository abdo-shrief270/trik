<?php

declare(strict_types=1);

use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

it('keeps a person\'s calendar and the workspace they opened last (#290, #296)', function (): void {
    $owner = ownerWithWorkspace('Mona Store');
    $h = ['Authorization' => $owner['headers']['Authorization']];
    inboxAs($h)->getJson('/v1/auth/me')->assertOk()->assertJsonPath('user.calendar', null)->assertJsonPath('last_workspace_id', null);

    inboxAs($h)->patchJson('/v1/auth/me', ['calendar' => 'hijri', 'last_workspace_id' => $owner['workspace']])->assertOk()
        ->assertJsonPath('user.calendar', 'hijri')->assertJsonPath('user.locale', 'ar');
    inboxAs($h)->getJson('/v1/auth/me')->assertJsonPath('user.calendar', 'hijri')->assertJsonPath('last_workspace_id', $owner['workspace']);
    inboxAs($h)->patchJson('/v1/auth/me', ['calendar' => null])->assertOk()->assertJsonPath('user.calendar', null);

    // only a workspace they belong to; a calendar Trik knows
    $other = ownerWithWorkspace('Other');
    inboxAs($h)->patchJson('/v1/auth/me', ['last_workspace_id' => $other['workspace']])->assertUnprocessable()->assertJsonValidationErrors(['last_workspace_id']);
    inboxAs($h)->patchJson('/v1/auth/me', ['calendar' => 'julian'])->assertUnprocessable()->assertJsonValidationErrors(['calendar']);
    expect(User::query()->find($owner['user']->id)?->last_workspace_id)->toBe($owner['workspace']);

    // removed from it: no longer offered
    WorkspaceMember::query()->where('user_id', $owner['user']->id)->delete();
    inboxAs($h)->getJson('/v1/auth/me')->assertOk()->assertJsonPath('last_workspace_id', null);
});
