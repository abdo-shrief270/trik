<?php

declare(strict_types=1);

namespace Modules\Search;

use App\Support\Modules\ModuleServiceProvider;

/**
 * Registered automatically. Migrations in database/migrations and routes in
 * src/Http/routes.php (mounted under /v1) are loaded by the base class.
 */
final class SearchServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        //
    }
}
