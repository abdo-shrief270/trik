<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Laravel\Sanctum\PersonalAccessToken;

/** Sanctum's API tokens, kept in the catalog (ADR 0015): a token is used before any workspace (or shard) is known. */
final class AccessToken extends PersonalAccessToken
{
    use OnCatalog;

    protected $table = 'personal_access_tokens';
}
