<?php

declare(strict_types=1);

namespace Modules\Identity\Application;

use Illuminate\Support\Facades\Hash;
use Modules\Identity\Infrastructure\Models\User;

/**
 * Identity services for another module's sign-in (the platform admin area, ADR 0013), so it never touches Identity's
 * models: check a password, check a two-step code, issue a narrowly scoped token.
 */
final class StaffCredentials
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    /** The user id for these credentials, or null. Always runs one hash check (no timing hint about the account). */
    public function check(string $email, string $password): ?string
    {
        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();
        $valid = Hash::check($password, $user->password ?? Hash::make('timing-equaliser'));

        // a suspended account (#423) fails like a wrong password: admin sign-in reveals nothing
        return $user !== null && $valid && $user->suspended_at === null ? $user->id : null;
    }

    public function twoFactorEnabled(string $userId): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $this->twoFactor->enabled($user);
    }

    /** A code from the authenticator app (not a recovery code: staff use their app). Each code works once. */
    public function checkCode(string $userId, string $code): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $this->twoFactor->verifyAppCode($user, $code);
    }

    /**
     * A bearer token with only these abilities, expiring at $expiresAt.
     *
     * @param  list<string>  $abilities
     * @return array{token: string, id: int}
     */
    public function issueToken(string $userId, string $name, array $abilities, \DateTimeInterface $expiresAt): array
    {
        $token = User::query()->findOrFail($userId)->createToken($name, $abilities, $expiresAt);

        return ['token' => $token->plainTextToken, 'id' => (int) $token->accessToken->getKey()];
    }

    /** @return array{id: string, name: string, email: string}|null */
    public function profile(string $userId): ?array
    {
        $user = User::query()->find($userId);

        return $user === null ? null : ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }

    public function idForEmail(string $email): ?string
    {
        $id = User::query()->where('email', mb_strtolower(trim($email)))->value('id');

        return is_string($id) ? $id : null;
    }
}
