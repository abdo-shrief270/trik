<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\CloudflareAccess;
use Modules\Platform\Infrastructure\Models\AuditEvent;

require_once __DIR__.'/../PlatformHelpers.php';

it('grants staff only from the command line, and only with two-step sign-in', function (): void {
    $noTwoFactor = paUser(null, twoFactor: false);
    expect(Artisan::call('trik:staff', ['action' => 'grant', 'email' => $noTwoFactor['user']->email, 'role' => 'admin']))->toBe(1)
        ->and(Artisan::output())->toContain('two-step sign-in');

    $staff = paUser(PlatformRole::Support);
    expect(Artisan::call('trik:staff', ['action' => 'list']))->toBe(0)->and(Artisan::output())->toContain($staff['user']->email);
    expect(AuditEvent::query()->where('action', 'staff.granted')->where('target_id', $staff['user']->id)->exists())->toBeTrue();

    expect(Artisan::call('trik:staff', ['action' => 'grant', 'email' => 'nobody@example.com', 'role' => 'admin']))->toBe(1);
    expect(Artisan::call('trik:staff', ['action' => 'grant', 'email' => $staff['user']->email, 'role' => 'god']))->toBe(2);
});

it('signs staff in with password and code; every failure looks the same', function (): void {
    $staff = paUser(PlatformRole::Admin);
    $outsider = paUser(null);
    $fail = fn (array $body) => test()->flushHeaders()->postJson('/v1/admin/session', $body)->assertStatus(422)->assertJsonPath('code', 'invalid-credentials');

    $fail(['email' => $staff['user']->email, 'password' => 'wrong', 'code' => paCode($staff['secret'])]);
    $fail(['email' => $staff['user']->email, 'password' => PA_PASSWORD, 'code' => '000000']);
    $fail(['email' => $outsider['user']->email, 'password' => PA_PASSWORD, 'code' => paCode($outsider['secret'])]);

    $headers = paSignIn($staff);
    paAs($headers)->getJson('/v1/admin/me')->assertOk()
        ->assertJsonPath('data.role', 'admin')->assertJsonPath('data.email', $staff['user']->email)
        ->assertJsonPath('data.permissions', fn (array $p) => in_array('platform.audit.view', $p, true) && ! in_array('platform.staff.manage', $p, true));
});

it('keeps admin tokens and normal tokens apart, and hides itself from everyone else', function (): void {
    $staff = paUser(PlatformRole::Owner);
    $admin = paSignIn($staff);

    // an admin token doesn't authenticate outside /v1/admin
    paAs($admin)->getJson('/v1/auth/me')->assertUnauthorized();

    // a normal token (even the same person's), a seller, or nobody: 404 on admin routes
    $normal = ['Authorization' => 'Bearer '.$staff['user']->createToken('normal')->plainTextToken];
    paAs($normal)->getJson('/v1/admin/me')->assertNotFound();
    paAs(ownerWithWorkspace()['headers'])->getJson('/v1/admin/audit')->assertNotFound();
    paAs([])->getJson('/v1/admin/me')->assertNotFound();
    paAs([])->getJson('/v1/admin/staff')->assertNotFound();
});

it('ends access when staff are revoked or lose two-step sign-in, and after 30 idle minutes', function (): void {
    $staff = paUser(PlatformRole::Admin);
    $headers = paSignIn($staff);
    Artisan::call('trik:staff', ['action' => 'revoke', 'email' => $staff['user']->email]);
    paAs($headers)->getJson('/v1/admin/me')->assertNotFound();
    paAs($headers)->getJson('/v1/admin/me')->assertNotFound(); // the token was deleted too

    $other = paUser(PlatformRole::Admin);
    $h2 = paSignIn($other);
    $other['user']->forceFill(['two_factor_confirmed_at' => null])->save();
    paAs($h2)->getJson('/v1/admin/me')->assertNotFound();

    $third = paUser(PlatformRole::Admin);
    $h3 = paSignIn($third);
    $this->travel(31)->minutes();
    paAs($h3)->getJson('/v1/admin/me')->assertStatus(401)->assertJsonPath('code', 'admin-session-expired');
});

it('asks for a fresh code for sensitive actions', function (): void {
    Route::middleware(['api', 'platform', 'platform.step-up'])->post('v1/admin/test-sensitive', fn () => response()->json(['ok' => true]));
    $staff = paUser(PlatformRole::Admin);
    $headers = paSignIn($staff);

    paAs($headers)->postJson('/v1/admin/test-sensitive')->assertOk(); // signing in counts
    $this->travel(11)->minutes();
    paAs($headers)->postJson('/v1/admin/test-sensitive')->assertStatus(401)->assertJsonPath('code', 'step-up-required');
    paAs($headers)->postJson('/v1/admin/step-up', ['code' => '000000'])->assertUnprocessable();
    $this->travel(30)->seconds(); // a new code, not the one used to sign in
    paAs($headers)->postJson('/v1/admin/step-up', ['code' => paCode($staff['secret'])])->assertOk();
    paAs($headers)->postJson('/v1/admin/test-sensitive')->assertOk();
});

it('gives each role its permissions only', function (): void {
    $support = paSignIn(paUser(PlatformRole::Support));
    paAs($support)->getJson('/v1/admin/audit')->assertForbidden();
    paAs($support)->getJson('/v1/admin/staff')->assertForbidden();

    $admin = paSignIn(paUser(PlatformRole::Admin));
    paAs($admin)->getJson('/v1/admin/audit')->assertOk();
    paAs($admin)->getJson('/v1/admin/staff')->assertOk()->assertJsonFragment(['role' => 'support']);
});

it('records every admin request, and the app can\'t rewrite the log', function (): void {
    $staff = paUser(PlatformRole::Owner);
    $headers = paSignIn($staff);
    paAs($headers)->getJson('/v1/admin/me')->assertOk();

    $request = AuditEvent::query()->where('action', 'request')->where('staff_user_id', $staff['user']->id)->latest('at')->firstOrFail();
    expect($request->data['route'])->toBe('platform.me')->and($request->data['status'])->toBe(200)
        ->and(AuditEvent::query()->where('action', 'session.started')->where('staff_user_id', $staff['user']->id)->exists())->toBeTrue();

    $partition = DB::connection('owner')->table('pg_class')->where('relname', 'like', 'platform\_audit\_events\_2%')->value('relname');
    foreach (['platform_audit_events', (string) $partition] as $table) {
        expect(fn () => DB::table($table)->update(['action' => 'tampered']))->toThrow(QueryException::class);
        expect(fn () => DB::table($table)->delete())->toThrow(QueryException::class);
    }
});

describe('Cloudflare Access', function (): void {
    beforeEach(function (): void {
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($this->key)['rsa'];
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        config(['trik.platform.access' => ['required' => true, 'team_domain' => 'trik.cloudflareaccess.com', 'aud' => 'aud-tag']]);
        Http::fake(['trik.cloudflareaccess.com/cdn-cgi/access/certs' => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]]])]);
        Cache::flush();
        $this->jwt = function (array $claims) use ($b64): string {
            $h = $b64(json_encode(['alg' => 'RS256', 'kid' => 'k1']));
            $p = $b64(json_encode([...['aud' => ['aud-tag'], 'iss' => 'https://trik.cloudflareaccess.com', 'exp' => time() + 300], ...$claims]));
            openssl_sign("{$h}.{$p}", $sig, $this->key, OPENSSL_ALGO_SHA256);

            return "{$h}.{$p}.".$b64($sig);
        };
    });

    it('lets in only requests Cloudflare Access signed, for the same person', function (): void {
        $staff = paUser(PlatformRole::Admin);
        $email = $staff['user']->email;
        $good = [CloudflareAccess::HEADER => ($this->jwt)(['email' => $email])];

        test()->flushHeaders()->postJson('/v1/admin/session', ['email' => $email, 'password' => PA_PASSWORD, 'code' => paCode($staff['secret'])])->assertNotFound();
        $headers = paSignIn($staff, $good);
        paAs($headers)->getJson('/v1/admin/me')->assertOk();

        $without = array_diff_key($headers, [CloudflareAccess::HEADER => true]);
        paAs($without)->getJson('/v1/admin/me')->assertNotFound();
        paAs([...$without, CloudflareAccess::HEADER => ($this->jwt)(['email' => $email, 'aud' => ['other-app']])])->getJson('/v1/admin/me')->assertNotFound();
        paAs([...$without, CloudflareAccess::HEADER => ($this->jwt)(['email' => $email, 'exp' => time() - 600])])->getJson('/v1/admin/me')->assertNotFound();
        paAs([...$without, CloudflareAccess::HEADER => ($this->jwt)(['email' => $email, 'iss' => 'https://evil.cloudflareaccess.com'])])->getJson('/v1/admin/me')->assertNotFound();
        $tampered = explode('.', ($this->jwt)(['email' => $email]));
        $tampered[1] = rtrim(strtr(base64_encode(json_encode(['aud' => ['aud-tag'], 'iss' => 'https://trik.cloudflareaccess.com', 'exp' => time() + 300, 'email' => $email, 'x' => 1])), '+/', '-_'), '=');
        paAs([...$without, CloudflareAccess::HEADER => implode('.', $tampered)])->getJson('/v1/admin/me')->assertNotFound();
    });

    it('refuses someone else\'s Cloudflare identity, and fails closed without configuration', function (): void {
        $staff = paUser(PlatformRole::Admin);
        $headers = paSignIn($staff, [CloudflareAccess::HEADER => ($this->jwt)(['email' => $staff['user']->email])]);
        paAs([...$headers, CloudflareAccess::HEADER => ($this->jwt)(['email' => 'someone-else@example.com'])])->getJson('/v1/admin/me')->assertNotFound();

        config(['trik.platform.access.aud' => '']);
        paAs($headers)->getJson('/v1/admin/me')->assertNotFound();
    });
});

describe('live updates of HQ', function (): void {
    beforeEach(fn () => config(['services.centrifugo.token_secret' => 'test-centrifugo-secret-at-least-32-characters']));

    it('opens to each role the areas it can see, and nothing of a workspace', function (): void {
        $channels = fn (PlatformRole $role): array => paAs(paSignIn(paUser($role)))->postJson('/v1/admin/realtime/token')->assertOk()->json('data.channels');

        $all = $channels(PlatformRole::Owner);
        expect($all)->toBe(array_map(fn (string $area): string => "workspace:hq:{$area}", array_keys(config('live.hq.areas'))));
        expect($channels(PlatformRole::Finance))->toContain('workspace:hq:workspaces', 'workspace:hq:plans')
            ->not->toContain('workspace:hq:desk', 'workspace:hq:audit', 'workspace:hq:health', 'workspace:hq:deletions', 'workspace:hq:staff');
        expect($channels(PlatformRole::Support))->toContain('workspace:hq:desk')->not->toContain('workspace:hq:health', 'workspace:hq:audit', 'workspace:hq:plans');
    });

    it('is not there for anyone who is not staff, and a seller\'s token never names it', function (): void {
        $seller = ownerWithWorkspace();
        paAs($seller['headers'])->postJson('/v1/admin/realtime/token')->assertNotFound();
        paAs([])->postJson('/v1/admin/realtime/token')->assertNotFound();
        expect(implode(' ', paAs($seller['headers'])->postJson('/v1/realtime/token')->assertOk()->json('data.channels')))->not->toContain('workspace:hq');
        // nor can anyone ask for the "workspace" hq
        paAs([...$seller['headers'], 'X-Workspace-Id' => 'hq'])->postJson('/v1/realtime/token')->assertStatus(400);
    });

    it('does not keep a session alive for a page nobody touches', function (): void {
        $staff = paSignIn(paUser(PlatformRole::Admin));
        foreach (range(1, 5) as $_) {
            $this->travel(5)->minutes();
            paAs([...$staff, 'X-Unattended' => '1'])->getJson('/v1/admin/me')->assertOk();
        }
        $this->travel(6)->minutes();
        paAs([...$staff, 'X-Unattended' => '1'])->getJson('/v1/admin/me')->assertUnauthorized()->assertJsonPath('code', 'admin-session-expired');
    });

    it('says nothing when a page is only read, whatever the read writes down', function (): void {
        $staff = paSignIn(paUser(PlatformRole::Owner));
        $seller = ownerWithWorkspace();
        app()->instance(Realtime::class, $rt = new RecordingRealtime);
        foreach (['me', 'overview', 'workspaces', "workspaces/{$seller['workspace']}", 'audit', 'users', 'desk/tickets', 'features', 'health', 'announcements'] as $page) {
            paAs($staff)->getJson("/v1/admin/{$page}")->assertOk();
        }
        foreach (['workspace/setup', 'crm/segments', 'whatsapp/numbers', 'orders/board', 'team/agents', 'inbox/conversations', 'auth/me'] as $page) {
            paAs($seller['headers'])->getJson("/v1/{$page}")->assertOk();
        }
        expect($rt->live)->toBe([]);
    });

    it('tells the staff\'s screens what changed, whoever changed it', function (): void {
        $staff = paSignIn(paUser(PlatformRole::Admin));
        $seller = ownerWithWorkspace();
        app()->instance(Realtime::class, $rt = new RecordingRealtime);
        paAs($seller['headers'])->postJson('/v1/support/tickets', ['subject' => 'Help', 'body' => 'Orders do not arrive'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        expect($rt->live)->toContain(['channel' => 'workspace:hq:desk', 'data' => ['type' => 'changed', 'area' => 'desk']]);

        $rt->live = [];
        paAs($staff)->putJson("/v1/admin/workspaces/{$seller['workspace']}/features/campaigns", ['enabled' => true, 'reason' => 'a pilot'])->assertOk();
        $channels = array_column($rt->live, 'channel');
        expect($channels)->toContain('workspace:hq:features', 'workspace:hq:audit', "workspace:{$seller['workspace']}");
    });
});
