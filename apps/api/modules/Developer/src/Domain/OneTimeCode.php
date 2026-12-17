<?php

declare(strict_types=1);

namespace Modules\Developer\Domain;

/** One-time codes (#287): digits only, from a CSPRNG; stored as an HMAC (the id is in it, so equal codes differ). */
final class OneTimeCode
{
    public const string SANDBOX = '000000';

    public static function generate(int $length): string
    {
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= (string) random_int(0, 9);
        }

        return $code;
    }

    public static function hash(string $pepper, string $id, string $code): string
    {
        return hash_hmac('sha256', $id.'|'.$code, $pepper);
    }
}
