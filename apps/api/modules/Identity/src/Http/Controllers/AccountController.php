<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Identity\Application\AccountSecurity;
use Modules\Identity\Infrastructure\Models\User;

/** A signed-in person's own account (S1, S2): password, email, other devices. AccountSecurity does the work. */
final class AccountController
{
    public function __construct(private readonly AccountSecurity $security) {}

    /** The current password and a new one (confirmed); every other device and browser is signed out. */
    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'confirmed', 'max:200', PasswordRule::min(10)->letters()->numbers()],
        ]);
        $user = $this->user($request);
        [$token, $session] = $this->current($request, $user);
        $signedOut = $this->security->changePassword($user, (string) $data['current_password'], (string) $data['password'], $token, $session);

        return response()->json(['data' => ['signed_out' => $signedOut]]);
    }

    /** Ask to use a new email: the password, then a link to the new address. Nothing changes until it is used. */
    public function requestEmailChange(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            // no quoted local parts: the address is printed in the notice to the old one, where `"[x](https://…)"@…` is a link
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'not_regex:/["\\[\\]()<>\\\\\\s]/'],
        ]);
        $email = $this->security->requestEmailChange($this->user($request), (string) $data['current_password'], (string) $data['email']);

        return response()->json(['data' => ['pending_email' => $email, 'expires_in_minutes' => AccountSecurity::EMAIL_LINK_MINUTES]], 202);
    }

    public function cancelEmailChange(Request $request): JsonResponse
    {
        $this->security->cancelEmailChange($this->user($request));

        return response()->json(null, 204);
    }

    /** The link's token (no session needed: the link may be opened on another device). */
    public function confirmEmailChange(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:100']]);
        $user = $this->security->confirmEmailChange((string) $data['token']);

        return response()->json(['data' => ['email' => $user->email]]);
    }

    public function signOutOthers(Request $request): JsonResponse
    {
        $user = $this->user($request);
        [$token, $session] = $this->current($request, $user);

        return response()->json(['data' => ['signed_out' => $this->security->signOutOthers($user, $token, $session)]]);
    }

    /** @return array{0: int|null, 1: string|null} the current token id and browser session id */
    private function current(Request $request, User $user): array
    {
        $token = $user->currentAccessToken();
        $tokenId = $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
        $session = $tokenId === null && $request->hasSession() ? $request->session()->getId() : null;

        return [$tokenId, $session];
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
