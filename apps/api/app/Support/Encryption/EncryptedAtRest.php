<?php

declare(strict_types=1);

namespace App\Support\Encryption;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;

/**
 * For models with `encrypted*` casts (#362): a value no key can decrypt throws UnreadableSecret, which names the
 * record, instead of a bare "The MAC is invalid." that callers can't tell apart and that ended in a 500.
 *
 * @mixin Model
 */
trait EncryptedAtRest
{
    /**
     * @param  string  $value
     * @return string
     */
    public function fromEncryptedString($value)
    {
        try {
            return static::currentEncrypter()->decrypt($value, false);
        } catch (DecryptException $e) {
            throw UnreadableSecret::of($this, $e);
        }
    }

    /**
     * An encrypted column counts as changed unless it holds the very same ciphertext. Laravel decrypts both values to
     * compare them, so replacing an unreadable value (connecting a number or store again) would throw.
     *
     * @param  string  $key
     * @return bool
     */
    public function originalIsEquivalent($key)
    {
        if ($this->isEncryptedCastable($key)) {
            return array_key_exists($key, $this->original) && ($this->attributes[$key] ?? null) === $this->original[$key];
        }

        return parent::originalIsEquivalent($key);
    }
}
