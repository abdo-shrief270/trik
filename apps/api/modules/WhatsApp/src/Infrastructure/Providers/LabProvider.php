<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use App\Support\Cache\Durable;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectedNumber;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\MediaFile;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\SendResult;
use Modules\WhatsApp\Domain\Template;

/**
 * The System Lab's provider (ADR 0014): numbers of sandbox workspaces only, never calls anyone. Sends get a
 * `wamid.lab.*` id (the Lab then posts their statuses, like a BSP would); the confirmation templates are approved
 * from the start, so journeys run the real confirmation engine. State that must outlive a request (templates created
 * in the lab) lives in the durable store (#361: shared by every process, never evicted; a few templates per number).
 */
final class LabProvider implements WhatsAppProvider
{
    public const array APPROVED = [
        'order_confirmation_ar' => 'ar',
        'order_confirmation_en' => 'en',
    ];

    public function __construct(private readonly ConnectedNumber $number) {}

    public function provider(): Provider
    {
        return Provider::Lab;
    }

    public function capabilities(): array
    {
        return Capability::cases();
    }

    public function supports(Capability $capability): bool
    {
        return true;
    }

    public function send(PhoneNumber $to, OutgoingMessage $message, ?string $replyToMessageId = null): SendResult
    {
        return new SendResult('wamid.lab.'.Str::lower(Str::random(24)));
    }

    public function markRead(string $messageId): void {}

    public function templates(): array
    {
        $templates = array_map(
            fn (string $name, string $language) => new Template($name, $language, 'APPROVED', 'utility', [], "lab-{$name}"),
            array_keys(self::APPROVED),
            self::APPROVED,
        );
        /** @var array<string, array{language: string, category: string, components: list<array<string, mixed>>}> $created */
        $created = Durable::store()->get($this->cacheKey(), []);
        foreach ($created as $name => $t) {
            $templates[] = new Template($name, $t['language'], 'APPROVED', $t['category'], $t['components'], "lab-{$name}");
        }

        return $templates;
    }

    public function createTemplate(string $name, string $language, string $category, array $components): string
    {
        $created = Durable::store()->get($this->cacheKey(), []);
        $created[$name] = ['language' => $language, 'category' => strtolower($category), 'components' => array_values($components)];
        Durable::store()->put($this->cacheKey(), $created, now()->addDays(30));

        return "lab-{$name}";
    }

    public function deleteTemplate(string $name): void
    {
        $created = Durable::store()->get($this->cacheKey(), []);
        unset($created[$name]);
        Durable::store()->put($this->cacheKey(), $created, now()->addDays(30));
    }

    public function downloadMedia(string $mediaId): MediaFile
    {
        return new MediaFile('image/png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') ?: '');
    }

    public function numberInfo(): NumberInfo
    {
        return new NumberInfo('+20 100 555 0000', 'Trik Lab', 'GREEN', 'TIER_1K');
    }

    public function configureWebhook(string $url, string $secret): void {}

    private function cacheKey(): string
    {
        return "lab:templates:{$this->number->id}";
    }
}
