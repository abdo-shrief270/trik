<?php

declare(strict_types=1);

namespace App\Support\Encryption;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;

/**
 * An encrypted column that neither APP_KEY nor APP_PREVIOUS_KEYS can decrypt (#362): typically a row a key rotation
 * missed after the old key was removed. Fails closed for that one record: webhooks answer 401, jobs fail without
 * retrying, the API answers 409 `secret-unreadable`. The message names the table and id only, never the value.
 */
final class UnreadableSecret extends DecryptException
{
    public function __construct(public readonly string $table, public readonly string $id, ?DecryptException $previous = null)
    {
        parent::__construct(
            "Encrypted data of {$table} {$id} can't be read with APP_KEY or APP_PREVIOUS_KEYS (see docs/runbooks/app-key-rotation.md).",
            0,
            $previous,
        );
    }

    public static function of(Model $model, ?DecryptException $previous = null): self
    {
        $key = $model->getKey();

        return new self($model->getTable(), is_scalar($key) ? (string) $key : '?', $previous);
    }
}
