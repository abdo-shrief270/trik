<?php

declare(strict_types=1);

namespace App\Support\Sharding;

use Illuminate\Database\Eloquent\Model;

/**
 * For models whose table lives in the catalog (config/shards.php, catalog_tables). While a workspace is active the
 * default connection is its shard (ADR 0015); these models stay on the catalog whatever is active.
 *
 * @mixin Model
 */
trait OnCatalog
{
    public function getConnectionName(): ?string
    {
        return app(Shards::class)->catalog();
    }
}
