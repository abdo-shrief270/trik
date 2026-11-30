<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Modules\WhatsApp\Application\Contracts\WebhookAdapter;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * Builds the adapter for a number from config('whatsapp.adapters'). Moving a number
 * to another provider is a data change (provider + credentials), never a code change.
 */
final class ProviderRegistry
{
    public function __construct(private readonly Container $container) {}

    public function for(ConnectedNumber $number): WhatsAppProvider
    {
        $this->fence($number->provider);
        $provider = $this->container->make($this->classFor($number->provider, 'provider'), ['number' => $number]);

        if (! $provider instanceof WhatsAppProvider) {
            throw new InvalidArgumentException("Adapter for {$number->provider->value} must implement WhatsAppProvider.");
        }

        return $provider;
    }

    public function webhooks(Provider $provider): WebhookAdapter
    {
        $adapter = $this->container->make($this->classFor($provider, 'webhook'));

        if (! $adapter instanceof WebhookAdapter) {
            throw new InvalidArgumentException("Webhook adapter for {$provider->value} must implement WebhookAdapter.");
        }

        return $adapter;
    }

    /** @return list<Provider> providers that can be connected in this environment */
    public function available(): array
    {
        /** @var array<string, array<string, mixed>> $adapters */
        $adapters = config('whatsapp.adapters', []);

        // what a seller may connect: never the lab provider (the System Lab creates those numbers itself)
        return array_values(array_filter(
            Provider::cases(),
            fn (Provider $p): bool => isset($adapters[$p->value]) && $p !== Provider::Lab && ($p !== Provider::Fake || ! app()->isProduction()),
        ));
    }

    /**
     * System Lab fence (ADR 0014): the lab provider works only for sandbox workspaces, and a sandbox workspace never
     * sends through a real provider. Checked against the active workspace on every use, so a moved or misconfigured
     * number can't cross over.
     */
    private function fence(Provider $provider): void
    {
        $workspace = app(TenantContext::class)->id();
        $sandbox = $workspace !== null && app(SandboxWorkspaces::class)->is($workspace);

        if ($provider === Provider::Lab ? ! $sandbox : ($sandbox && $provider !== Provider::Fake)) {
            throw new InvalidArgumentException("Provider {$provider->value} isn't allowed in this workspace.");
        }
        // suspended by Trik staff (#423): a permanent failure for whatever was about to be sent
        if ($workspace !== null && WorkspaceStatus::suspended($workspace)) {
            throw new ProviderRequestFailed('This workspace is suspended by Trik.', false, null, 'workspace-suspended');
        }
    }

    private function classFor(Provider $provider, string $kind): string
    {
        $class = config("whatsapp.adapters.{$provider->value}.{$kind}");

        if (! is_string($class) || $class === '' || ($provider !== Provider::Lab && ! in_array($provider, $this->available(), true))) {
            throw new InvalidArgumentException("No {$kind} adapter for {$provider->value}.");
        }

        return $class;
    }
}
