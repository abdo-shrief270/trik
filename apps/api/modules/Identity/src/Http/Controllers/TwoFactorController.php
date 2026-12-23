<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\BrowserLocale;
use Modules\Identity\Application\TwoFactor;
use Modules\Identity\Http\Controllers\Concerns\StartsSessions;
use Modules\Identity\Infrastructure\Models\User;

/** Two-step sign-in: setting it up for yourself, and finishing a sign-in with a code (#36). */
final class TwoFactorController
{
    use StartsSessions;

    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function setup(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);

        return response()->json(['data' => $this->twoFactor->setup($this->user($request), $data['password'])])->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);

        return response()->json(['data' => ['recovery_codes' => $this->twoFactor->confirm($this->user($request), $data['code'])]])->header('Cache-Control', 'no-store');
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string'], 'code' => ['required', 'string', 'max:20']]);
        $this->twoFactor->disable($this->user($request), $data['password'], $data['code']);

        return response()->json(null, 204);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);

        return response()->json(['data' => ['recovery_codes' => $this->twoFactor->regenerateRecoveryCodes($this->user($request), $data['password'])]])->header('Cache-Control', 'no-store');
    }

    /** The second step of signing in: a code (or recovery code) for the challenge the password step gave. */
    public function challenge(Request $request, BrowserLocale $browser): JsonResponse
    {
        $data = $request->validate([
            'challenge' => ['required', 'string', 'size:64'],
            'code' => ['required', 'string', 'max:20'],
            'device_name' => ['sometimes', 'string', 'max:100'],
        ]);

        $user = $this->twoFactor->completeChallenge($data['challenge'], $data['code']);
        $browser->adopt($user, $request);

        return response()->json(['user' => AuthController::payload($user, true), ...$this->startSession($request, $user, twoFactor: true)]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
