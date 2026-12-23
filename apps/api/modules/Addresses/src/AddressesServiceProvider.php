<?php

declare(strict_types=1);

namespace Modules\Addresses;

use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;
use Modules\Addresses\Application\WorkspaceCountries;
use Modules\Workspaces\Application\Events\WorkspaceCountryChanged;

/** Egyptian address data and the structured address used on orders. */
final class AddressesServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        $this->app->scoped(WorkspaceCountries::class); // memoised per request or job (Octane)
    }

    protected function bootModule(): void
    {
        // app(): the current request's (or job's) instance, never the boot container's
        Event::listen(WorkspaceCountryChanged::class, function (WorkspaceCountryChanged $event): void {
            app(WorkspaceCountries::class)->forget($event->workspaceId);
        });
    }
}
