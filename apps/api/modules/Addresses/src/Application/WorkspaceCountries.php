<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Modules\Addresses\Domain\Country;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * A workspace's country (Settings → Localisation, #296) read once per workspace for a request or a job, not once per
 * recorded order: a webhook drain or a store backfill records orders in bulk, and each one needs the country twice
 * (the calling code of a local number, the store's country for the address).
 *
 * Octane-safe: bound `scoped` (Octane flushes it after every request, the queue worker before every job), keyed by
 * workspace id (a request or job that touches several workspaces never mixes them up), and forgotten as soon as the
 * country changes (`WorkspaceCountryChanged`, AddressesServiceProvider). Resolve it with `app()` where it is used,
 * never hold it in a longer-lived object.
 */
final class WorkspaceCountries
{
    /** @var array<string, string> workspace id => country code as stored */
    private array $countries = [];

    public function __construct(private readonly WorkspaceLocale $locale) {}

    /** The workspace's country code (`EG` by default). */
    public function of(string $workspaceId): string
    {
        return $this->countries[$workspaceId] ??= $this->locale->get($workspaceId)['country'];
    }

    /**
     * The calling code a local number typed in this workspace gets: the same answer as WorkspaceLocale::callingCode()
     * (Egypt, and outside a workspace, keep the configured default).
     */
    public function callingCode(?string $workspaceId): string
    {
        $country = $workspaceId === null ? null : Country::tryFrom($this->of($workspaceId));

        return $country === null || $country === Country::Egypt ? (string) config('whatsapp.default_country_code', '20') : $country->callingCode();
    }

    public function forget(string $workspaceId): void
    {
        unset($this->countries[$workspaceId]);
    }
}
