<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Onboarding;

/**
 * How the seller's browser continues an onboarding (#48, #330):
 *  - `redirect`: open `url` (360dialog's integrated onboarding); the provider sends the browser back to Trik with the state;
 *  - `embedded_signup`: run Meta's Embedded Signup with `config` (Facebook JS SDK, FB.login with config_id);
 *  - `instant`: nothing to open (the Fake provider): complete it at once.
 */
final readonly class OnboardingLaunch
{
    /** @param array<string, mixed> $config */
    public function __construct(public string $kind, public ?string $url = null, public array $config = []) {}

    /** @return array{kind: string, url: string|null, config: array<string, mixed>} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'url' => $this->url, 'config' => $this->config];
    }
}
