<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Cache\Durable;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Identity\Application\StaffCredentials;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Http\Middleware\RequirePlatform;
use Modules\Platform\Infrastructure\CloudflareAccess;
use Modules\Platform\Infrastructure\PlatformGate;

/**
 * Admin sign-in (ADR 0013 §3): email, password and a code from the authenticator app, through Cloudflare Access.
 * Gives a bearer token that only works on /v1/admin (8 hours at most, 30 idle minutes). Every failure looks the same:
 * a wrong password, someone who isn't staff, no 2FA, a wrong code.
 */
final class SessionController
{
    public function __construct(
        private readonly StaffCredentials $identity,
        private readonly StaffDirectory $staff,
        private readonly PlatformAudit $audit,
    ) {}

    public function store(Request $request, CloudflareAccess $access): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:10'],
        ]);
        $email = mb_strtolower(trim($data['email']));

        $claims = $access->verify($request);
        if ($claims === null) {
            throw Problem::notFound();
        }

        $limiter = 'platform-sign-in:'.sha1($email);
        if (RateLimiter::tooManyAttempts($limiter, 5)) {
            throw Problem::make(429, 'rate-limited', 'Too many tries. Wait a few minutes.');
        }

        $userId = $this->identity->check($email, $data['password']);
        $role = $userId !== null ? $this->staff->roleOf($userId) : null;
        $ok = $userId !== null && $role !== null
            && ($claims['email'] === null || $claims['email'] === $email)
            && $this->identity->twoFactorEnabled($userId)
            && $this->identity->checkCode($userId, $data['code']);

        if (! $ok || $userId === null || $role === null) {
            RateLimiter::hit($limiter, 900);
            $this->audit->record('session.refused', $email, data: ['reason' => 'credentials']);
            throw Problem::make(422, 'invalid-credentials', 'Those details are not right.');
        }
        RateLimiter::clear($limiter);

        $expires = now()->addHours((int) config('trik.platform.session.max_hours', 8));
        $token = $this->identity->issueToken($userId, 'platform', [RequirePlatform::ABILITY], $expires);
        Durable::store()->put(RequirePlatform::idleKey($token['id']), true, now()->addMinutes((int) config('trik.platform.session.idle_minutes', 30)));
        // signing in with a fresh code counts as a step-up
        Durable::store()->put(RequirePlatform::stepUpKey($token['id']), true, now()->addMinutes((int) config('trik.platform.session.step_up_minutes', 10)));

        app(StaffContext::class)->set($userId, $role, $email, $token['id']);
        $this->audit->record('session.started', $email, data: ['role' => $role->value, 'expires_at' => $expires->toIso8601String()]);

        return response()->json(['data' => [
            'token' => $token['token'],
            'expires_at' => $expires->toIso8601String(),
            'staff' => self::staffPayload($userId, $role->value, $email, $this->identity->profile($userId)['name'] ?? ''),
        ]], 201)->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request): JsonResponse
    {
        $staff = app(StaffContext::class);
        $tokenId = (int) $staff->tokenId();
        Durable::store()->forget(RequirePlatform::idleKey($tokenId));
        Durable::store()->forget(RequirePlatform::stepUpKey($tokenId));
        $request->user()?->currentAccessToken()?->delete();
        $this->audit->record('session.ended', (string) $staff->email());

        return response()->json(null, 204);
    }

    public function me(): JsonResponse
    {
        $staff = app(StaffContext::class);
        $userId = (string) $staff->userId();

        return response()->json(['data' => self::staffPayload($userId, (string) $staff->role()?->value, (string) $staff->email(), $this->identity->profile($userId)['name'] ?? '')]);
    }

    public function stepUp(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $staff = app(StaffContext::class);

        if (! $this->identity->checkCode((string) $staff->userId(), $data['code'])) {
            $this->audit->record('step_up.refused', (string) $staff->email());
            throw Problem::invalid(['code' => ['That code is not right.']]);
        }

        $minutes = (int) config('trik.platform.session.step_up_minutes', 10);
        Durable::store()->put(RequirePlatform::stepUpKey((int) $staff->tokenId()), true, now()->addMinutes($minutes));
        $this->audit->record('step_up.done', (string) $staff->email());

        return response()->json(['data' => ['valid_until' => now()->addMinutes($minutes)->toIso8601String()]]);
    }

    /** @return array{id: string, name: string, email: string, role: string, permissions: list<string>} */
    private static function staffPayload(string $userId, string $role, string $email, string $name): array
    {
        $roleEnum = PlatformRole::from($role);

        return ['id' => $userId, 'name' => $name, 'email' => $email, 'role' => $role, 'permissions' => PlatformGate::registry()->expand($roleEnum->grants())];
    }
}
