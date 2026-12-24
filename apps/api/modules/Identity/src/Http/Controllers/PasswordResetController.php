<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use App\Support\Sharding\Catalog;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;

final class PasswordResetController
{
    /** Always answers the same way, so it cannot be used to find out which emails have accounts. */
    public function sendLink(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        // only an address with an account gets as far as the queue: when that is down it is reported, and the answer stays the same
        rescue(fn () => Password::sendResetLink(['email' => mb_strtolower($request->string('email')->toString())]));

        return response()->json(['message' => 'If that email has an account, a reset link is on its way.']);
    }

    public function reset(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        $status = Password::reset(
            [
                'email' => mb_strtolower($request->string('email')->toString()),
                'password' => $request->string('password')->toString(),
                'password_confirmation' => $request->string('password_confirmation')->toString(),
                'token' => $request->string('token')->toString(),
            ],
            // one transaction: the new password, the sign-outs and the platform audit row (a PasswordReset listener)
            // commit together. Only a valid token reaches this callback: a failed reset records nothing.
            function (User $user, string $password): void {
                Catalog::transaction(function () use ($user, $password): void {
                    $user->forceFill(['password' => $password, 'remember_token' => Str::random(60), ...User::NO_PENDING_EMAIL])->save();
                    $user->tokens()->delete(); // sign out every device…
                    DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete(); // …and every browser
                    event(new PasswordReset($user));
                });
                // the owner hears of it, whoever had the link: at the account's own address. The password is saved by
                // now: a queue that is down is reported, it must not fail the reset and leave the link usable
                rescue(fn () => $user->notify(new AccountNotice('password_reset')));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            // the same answer for a bad link and an address without an account: it never tells who has one
            throw ValidationException::withMessages(['email' => __('passwords.token')]);
        }

        return response()->json(['message' => __('passwords.reset')]);
    }
}
