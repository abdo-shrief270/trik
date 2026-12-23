<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Application\MailRecipients;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Notifications\WorkspaceInvitationMail;

it('writes to each person in their language, and to an address without an account in the workspace\'s', function (): void {
    $owner = ownerWithWorkspace('Nour Store');
    User::query()->whereKey($owner['user']->id)->update(['locale' => 'en', 'name' => 'Nour Ali']);
    $agent = teammate($owner['workspace'], WorkspaceRole::Agent);
    User::query()->whereKey($agent['user']->id)->update(['locale' => 'ar']);

    $people = app(MailRecipients::class)->of($owner['workspace'], [mb_strtoupper($owner['user']->email), $agent['user']->email, 'books@accountant.example', $owner['user']->email, '', null]);

    expect(array_map(fn ($p): array => [$p->email, $p->locale], $people))->toBe([
        [$owner['user']->email, 'en'], [$agent['user']->email, 'ar'], ['books@accountant.example', 'en'],
    ])->and($people[0]->name)->toBe('Nour Ali')->and($people[2]->name)->toBe('');

    User::query()->whereKey($owner['user']->id)->update(['locale' => 'ar']);
    expect(app(MailRecipients::class)->workspaceLocale($owner['workspace']))->toBe('ar')
        ->and(app(MailRecipients::class)->workspaceLocale('019b45e2-0000-7000-8000-00000000dead'))->toBe('ar');
});

it('invites someone without an account in the workspace\'s language, with their role', function (): void {
    Notification::fake();
    $owner = ownerWithWorkspace('Nour Store');
    User::query()->whereKey($owner['user']->id)->update(['locale' => 'en']);
    inboxAs($owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/workspace/invitations', ['email' => 'karim@example.com', 'role' => 'supervisor'])->assertCreated();

    Notification::assertSentOnDemand(WorkspaceInvitationMail::class, fn (WorkspaceInvitationMail $n, array $c, object $to): bool => $n->locale === 'en'
        && $n->role === 'supervisor' && $n->recipientName === '' && $to->routes['mail'] === 'karim@example.com');
});
