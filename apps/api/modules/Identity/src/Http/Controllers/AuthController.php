<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Inbox\WorkspaceBadges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Identity\Application\AccountSecurity;
use Modules\Identity\Application\BrowserLocale;
use Modules\Identity\Application\RegisterUser;
use Modules\Identity\Application\TwoFactor;
use Modules\Identity\Http\Controllers\Concerns\StartsSessions;
use Modules\Identity\Http\Requests\LoginRequest;
use Modules\Identity\Http\Requests\RegisterRequest;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Application\OrganizationData;
use Modules\Workspaces\Application\WorkspaceData;
use Modules\Workspaces\Application\WorkspaceDirectory;

final class AuthController
{
    use StartsSessions;

    public function register(RegisterRequest $request, RegisterUser $register): JsonResponse
    {
        /** @var array{name: string, email: string, password: string, workspace_name?: string|null, invitation?: string|null} $data */
        $data = $request->validated();

        [$user, $workspace] = $register->handle($data['name'], $data['email'], $data['password'], $data['workspace_name'] ?? null, $data['invitation'] ?? null, $request->locale());

        return response()->json([
            'user' => $this->userPayload($user),
            'workspace' => $workspace->toArray(),
            ...$this->startSession($request, $user, signedUp: true),
        ], 201);
    }

    public function login(LoginRequest $request, TwoFactor $twoFactor, BrowserLocale $browser): JsonResponse
    {
        $user = $request->authenticate();

        // With two-step sign-in, the password only earns a challenge: no session or token until a code (#36).
        if ($twoFactor->enabled($user)) {
            return response()->json(['two_factor' => true, 'challenge' => $twoFactor->challenge($user)])->header('Cache-Control', 'no-store');
        }

        $browser->adopt($user, $request);

        return response()->json(['user' => $this->userPayload($user), ...$this->startSession($request, $user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        } else {
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return response()->json(null, 204);
    }

    public function me(Request $request, WorkspaceDirectory $directory, WorkspaceBadges $badges, BrowserLocale $browser): JsonResponse
    {
        $user = $this->user($request);
        $browser->adopt($user, $request); // once, for someone whose language was never set
        $workspaces = $directory->forUser($user->id);
        // where work is waiting, per workspace (maintained counters: one query whatever the count)
        $counts = $badges->forUser($user->id, array_map(fn (WorkspaceData $w): string => $w->id, $workspaces));
        $withBadges = fn (array $w): array => [...$w, 'badges' => $counts[$w['id']] ?? ['unread' => 0, 'assigned_to_me' => 0]];

        $ids = array_map(fn (WorkspaceData $w): string => $w->id, $workspaces);

        return response()->json([
            'user' => $this->userPayload($user),
            // the workspace they last opened (#290), while they still belong to it: for a device that remembers none
            'last_workspace_id' => in_array($user->last_workspace_id, $ids, true) ? $user->last_workspace_id : null,
            'workspaces' => array_map(fn (WorkspaceData $w): array => $withBadges($w->toArray()), $workspaces),
            'organizations' => array_map(fn (OrganizationData $o): array => [
                ...$o->toArray(),
                'workspaces' => array_map($withBadges, $o->toArray()['workspaces']),
            ], $directory->organizationsFor($user->id)),
        ]);
    }

    /**
     * Change your own settings: your name (S1), the language of the app and of the emails Trik sends you (#89; set: the browser's never
     * replaces it), the calendar the apps show dates in (#296: `gregorian`, `hijri`, or null for the workspace's), and the
     * workspace you opened last (#290: the switcher's fallback on a device that remembers none; one you belong to).
     */
    public function update(Request $request, WorkspaceDirectory $directory): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['sometimes', 'string', Rule::in(User::LOCALES)],
            'calendar' => ['sometimes', 'nullable', 'string', Rule::in(User::CALENDARS)],
            'last_workspace_id' => ['sometimes', 'nullable', 'uuid'],
            'name' => ['sometimes', 'string', 'min:1', 'max:120'], // as at sign-up
        ]);
        if ($data === []) {
            throw Problem::invalid(['locale' => ['Send name, locale, calendar or last_workspace_id.']]);
        }
        $user = $this->user($request);
        if (isset($data['last_workspace_id']) && $directory->find($data['last_workspace_id'], $user->id) === null) {
            throw Problem::invalid(['last_workspace_id' => ['Not a workspace you belong to.']]);
        }
        $changes = [];
        if (isset($data['locale'])) {
            $changes += ['locale' => $data['locale'], 'locale_set_at' => now()];
        }
        if (isset($data['name'])) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $data['name']));
            $changes['name'] = $name !== '' ? $name : throw Problem::invalid(['name' => ['Type your name.']]);
        }
        foreach (['calendar', 'last_workspace_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $changes[$key] = $data[$key];
            }
        }
        $user->forceFill($changes)->save();

        return response()->json(['user' => $this->userPayload($user)]);
    }

    /** @return array<string, mixed> */
    private function userPayload(User $user): array
    {
        return [
            ...self::payload($user, $user->two_factor_confirmed_at !== null),
            // S1, S2: the email waiting for its link (while the link works), and the recovery codes left
            'pending_email' => $user->pending_email !== null && $user->pending_email_expires_at?->isFuture() === true ? $user->pending_email : null,
            'recovery_codes_left' => AccountSecurity::recoveryCodesLeft($user),
        ];
    }

    /** @return array{id: string, name: string, email: string, email_verified: bool, two_factor: bool, locale: string, calendar: string|null} */
    public static function payload(User $user, bool $twoFactor): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(),
            'two_factor' => $twoFactor,
            'locale' => $user->preferredLocale(),
            'calendar' => $user->calendar,
        ];
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
