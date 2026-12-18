<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Application\MetaClients;
use Modules\Channels\Infrastructure\Meta\FakeMetaMessaging;
use Modules\Channels\Infrastructure\Meta\GraphMetaMessaging;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

beforeEach(function (): void {
    config(['channels.meta.client' => 'fake', 'channels.meta.app_id' => '123456', 'channels.meta.login_config_id' => 'cfg-1']);
    app()->instance(Realtime::class, new RecordingRealtime);
});

/** @return array{session: array<string, mixed>, pages: list<array<string, mixed>>} */
function wp26Login(array $headers, string $code = 'fake-code-1'): array
{
    $session = inboxAs($headers)->postJson('/v1/channels/meta/connect')->assertCreated()->json('data');
    $pages = inboxAs($headers)->postJson("/v1/channels/meta/connect/{$session['id']}/authorize", ['state' => $session['state'], 'code' => $code])->assertOk()->json('data.pages');

    return ['session' => $session, 'pages' => $pages];
}

it('connects a Page as Messenger and its Instagram account, with the token encrypted and never shown', function (): void {
    $owner = ownerWithWorkspace();
    ['session' => $session, 'pages' => $pages] = wp26Login($owner['headers']);
    expect($session['launch'])->toMatchArray(['type' => 'facebook_login_for_business', 'app_id' => '123456', 'config_id' => 'cfg-1', 'state' => $session['state']])
        ->and(strlen($session['state']))->toBe(48)
        ->and($pages)->toHaveCount(2)
        ->and(json_encode($pages))->not->toContain('token');

    $page = $pages[0];
    $accounts = inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/accounts", [
        'state' => $session['state'], 'page_id' => $page['id'], 'channels' => ['messenger', 'instagram'],
    ])->assertCreated()->json('data');

    expect(array_column($accounts, 'kind'))->toBe(['messenger', 'instagram'])
        ->and($accounts[1]['external_id'])->toBe($page['instagram']['id'])
        ->and($accounts[1]['page_id'])->toBe($page['id'])
        ->and(json_encode($accounts))->not->toContain('fake-page-token');
    $stored = inWs($owner['workspace'], fn () => DB::table('channels_accounts')->where('kind', 'messenger')->value('credentials'));
    expect($stored)->not->toContain('fake-page-token')
        ->and(inWs($owner['workspace'], fn () => DB::table('channels_connect_sessions')->value('user_token')))->not->toContain('fake-user-token')
        ->and(app(FakeMetaMessaging::class)->callsTo('subscribe'))->toBe([[$page['id']]]);

    inboxAs($owner['headers'])->getJson('/v1/channels/accounts')->assertOk()->assertJsonCount(2, 'data');
    inboxAs($owner['headers'])->getJson('/v1/channels/accounts?kind=instagram')->assertOk()->assertJsonCount(1, 'data');
});

it('refuses a wrong state, another workspace, an expired login, a Page not granted, and Instagram without an account', function (): void {
    $owner = ownerWithWorkspace('A');
    $other = ownerWithWorkspace('B');
    ['session' => $session, 'pages' => $pages] = wp26Login($owner['headers']);

    inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/accounts", ['state' => str_repeat('x', 48), 'page_id' => $pages[0]['id'], 'channels' => ['messenger']])
        ->assertForbidden()->assertJsonPath('code', 'connect-state-invalid');
    inboxAs($other['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/accounts", ['state' => $session['state'], 'page_id' => $pages[0]['id'], 'channels' => ['messenger']])
        ->assertNotFound();
    inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/accounts", ['state' => $session['state'], 'page_id' => '999', 'channels' => ['messenger']])
        ->assertStatus(422);
    inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/accounts", ['state' => $session['state'], 'page_id' => $pages[1]['id'], 'channels' => ['instagram']])
        ->assertStatus(422)->assertJsonPath('code', 'no-instagram-account');
    inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/accounts", ['state' => $session['state'], 'page_id' => $pages[0]['id'], 'channels' => ['sms']])
        ->assertStatus(422);

    $fresh = inboxAs($owner['headers'])->postJson('/v1/channels/meta/connect')->json('data');
    inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$fresh['id']}/authorize", ['state' => $fresh['state'], 'code' => 'fake-invalid'])
        ->assertStatus(422)->assertJsonPath('code', 'connect-token-invalid');
    $this->travel(61)->minutes();
    inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$fresh['id']}/authorize", ['state' => $fresh['state'], 'code' => 'fake-code-1'])
        ->assertStatus(410)->assertJsonPath('code', 'connect-expired');
});

it('refuses a Page connected in another workspace, and reconnects a disconnected one with its history', function (): void {
    $a = ownerWithWorkspace('A');
    $b = ownerWithWorkspace('B');
    ['session' => $s, 'pages' => $pages] = wp26Login($a['headers']);
    $account = inboxAs($a['headers'])->postJson("/v1/channels/meta/connect/{$s['id']}/accounts", ['state' => $s['state'], 'page_id' => $pages[0]['id'], 'channels' => ['messenger']])
        ->assertCreated()->json('data.0');

    ['session' => $s2] = wp26Login($b['headers']);
    inboxAs($b['headers'])->postJson("/v1/channels/meta/connect/{$s2['id']}/accounts", ['state' => $s2['state'], 'page_id' => $pages[0]['id'], 'channels' => ['messenger']])
        ->assertStatus(409)->assertJsonPath('code', 'account-connected-elsewhere');

    inboxAs($a['headers'])->deleteJson("/v1/channels/accounts/{$account['id']}")->assertOk();
    inboxAs($b['headers'])->deleteJson("/v1/channels/accounts/{$account['id']}")->assertNotFound();
    ['session' => $s3, 'pages' => $pages3] = wp26Login($a['headers']);
    $again = inboxAs($a['headers'])->postJson("/v1/channels/meta/connect/{$s3['id']}/accounts", ['state' => $s3['state'], 'page_id' => $pages3[0]['id'], 'channels' => ['messenger']])
        ->assertCreated()->json('data.0');
    expect($again['id'])->toBe($account['id'])->and($again['status'])->toBe('active');
});

it('lets only owners and admins connect accounts; supervisors and marketers see them', function (): void {
    $owner = ownerWithWorkspace();
    foreach ([WorkspaceRole::Agent, WorkspaceRole::Marketer, WorkspaceRole::Supervisor, WorkspaceRole::ReadOnly] as $role) {
        $member = teammate($owner['workspace'], $role);
        inboxAs($member['headers'])->postJson('/v1/channels/meta/connect')->assertForbidden();
        inboxAs($member['headers'])->postJson('/v1/channels/web-widgets', ['name' => 'x', 'allowed_origins' => ['https://shop.example']])->assertForbidden();
    }
    inboxAs(teammate($owner['workspace'], WorkspaceRole::Agent)['headers'])->getJson('/v1/channels/accounts')->assertForbidden();
    inboxAs(teammate($owner['workspace'], WorkspaceRole::Marketer)['headers'])->getJson('/v1/channels/accounts')->assertOk();
    inboxAs(teammate($owner['workspace'], WorkspaceRole::Admin)['headers'])->postJson('/v1/channels/meta/connect')->assertCreated();
});

it('is not there while Instagram and Messenger are both off', function (): void {
    $owner = ownerWithWorkspace();
    wp26FeatureOff($owner['workspace'], 'instagram');
    wp26FeatureOff($owner['workspace'], 'messenger');
    inboxAs($owner['headers'])->postJson('/v1/channels/meta/connect')->assertNotFound();
    inboxAs($owner['headers'])->getJson('/v1/channels/comments')->assertNotFound();
});

it('never lets a System Lab workspace call Meta, and refuses the fake client in production', function (): void {
    config(['channels.meta.client' => 'graph']);
    $owner = ownerWithWorkspace();
    expect(inWs($owner['workspace'], fn () => app(MetaClients::class)->for($owner['workspace'])))->toBeInstanceOf(GraphMetaMessaging::class);
    $sandbox = app(SandboxWorkspaces::class)->create('Lab', $owner['user']->id);
    expect(app(MetaClients::class)->for($sandbox->id))->toBeInstanceOf(FakeMetaMessaging::class);

    config(['channels.meta.client' => 'fake']);
    app()->detectEnvironment(fn (): string => 'production');
    try {
        expect(fn () => app(MetaClients::class)->for($owner['workspace']))->toThrow(MetaRequestFailed::class);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});
