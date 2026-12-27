<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use App\Support\Cache\Durable;
use DateTimeInterface;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectedNumber;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\MediaFile;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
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

 *
 * Like WhatsApp, it refuses a template the number doesn't have approved in that language (Meta's 132001), so the Lab
 * shows the same failure a seller would get.
 */
final class LabProvider implements WhatsAppProvider
{
    /**
     * The confirmation templates as Settings → WhatsApp creates them (apps/web CONFIRMATION_PRESET): {{1}} name,
     * {{2}} order number, {{3}} amount; quick replies Confirm, Change, Cancel (the confirmation engine's order).
     *
     * @var array<string, array{language: string, body: string, examples: list<string>, buttons: list<string>}>
     */
    public const array APPROVED = [
        'order_confirmation_ar' => [
            'language' => 'ar',
            'body' => 'أهلاً {{1}} 👋 طلبك رقم {{2}} وصلنا، والمطلوب عند الاستلام {{3}}. تأكد الطلب؟',
            'examples' => ['منى', '1048', '950 ج.م'],
            'buttons' => ['تأكيد', 'تعديل', 'إلغاء'],
        ],
        'order_confirmation_en' => [
            'language' => 'en',
            'body' => 'Hi {{1}} 👋 We got your order {{2}}. You pay {{3}} on delivery. Shall we confirm it?',
            'examples' => ['Mona', '1048', 'EGP 950'],
            'buttons' => ['Confirm', 'Change', 'Cancel'],
        ],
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

    public function send(PhoneNumber $to, OutgoingMessage $message, ?string $replyToMessageId = null, ?string $rowId = null): SendResult
    {
        if ($message instanceof TemplateMessage && ! $this->hasApproved($message)) {
            throw new ProviderRequestFailed("(#132001) Template name does not exist in the translation: {$message->name} ({$message->language})", retryable: false, httpStatus: 404, providerCode: '132001');
        }

        return new SendResult('wamid.lab.'.Str::lower(Str::random(24)));
    }

    public function markRead(string $messageId): void {}

    /** Local (no provider call), so the deadline never runs out. */
    public function templates(?DateTimeInterface $deadline = null): array
    {
        $templates = [];
        foreach (self::APPROVED as $name => $t) {
            $templates[] = new Template($name, $t['language'], 'APPROVED', 'utility', [
                ['type' => 'BODY', 'text' => $t['body'], 'example' => ['body_text' => [$t['examples']]]],
                ['type' => 'BUTTONS', 'buttons' => array_map(fn (string $text): array => ['type' => 'QUICK_REPLY', 'text' => $text], $t['buttons'])],
            ], "lab-{$name}");
        }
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

    /** Approved again at once, like a create (the Lab never reviews). */
    public function editTemplate(string $templateId, string $category, array $components): void
    {
        $created = Durable::store()->get($this->cacheKey(), []);
        foreach ($created as $name => $t) {
            if ("lab-{$name}" === $templateId) {
                $created[$name] = ['language' => $t['language'], 'category' => strtolower($category), 'components' => array_values($components)];
                Durable::store()->put($this->cacheKey(), $created, now()->addDays(30));

                return;
            }
        }

        throw new ProviderRequestFailed('No such template.', retryable: false, httpStatus: 404, providerCode: '100');
    }

    public function deleteTemplate(string $name): void
    {
        $created = Durable::store()->get($this->cacheKey(), []);
        unset($created[$name]);
        Durable::store()->put($this->cacheKey(), $created, now()->addDays(30));
    }

    /** Never calls WhatsApp: a lab upload gets a made-up id. */
    public function uploadMedia(string $mimeType, string $filename, mixed $body): string
    {
        return 'lab-media-'.Str::lower(Str::random(16));
    }

    public function downloadMedia(string $mediaId, ?int $maxBytes = null): MediaFile
    {
        return new MediaFile('image/png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') ?: '');
    }

    public function numberInfo(): NumberInfo
    {
        return new NumberInfo('+20 100 555 0000', 'Trik Lab', 'GREEN', 'TIER_UNLIMITED', 'STANDARD', 'APPROVED', 'CONNECTED');
    }

    public function configureWebhook(string $url, string $secret): void {}

    /** The built-in templates without a cache read (the Lab's load runs send thousands of confirmations), then created ones. */
    private function hasApproved(TemplateMessage $message): bool
    {
        if ((self::APPROVED[$message->name]['language'] ?? null) === $message->language) {
            return true;
        }

        foreach ($this->templates() as $t) {
            if ($t->name === $message->name && $t->language === $message->language && strtolower($t->status) === 'approved') {
                return true;
            }
        }

        return false;
    }

    private function cacheKey(): string
    {
        return "lab:templates:{$this->number->id}";
    }
}
