<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use DateTimeInterface;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectedNumber;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Exceptions\MediaTooLarge;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\MediaFile;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\SendResult;
use Modules\WhatsApp\Domain\Template;

/** Local development and tests. Never available in production. */
final class FakeProvider implements WhatsAppProvider
{
    public function __construct(private readonly ConnectedNumber $number, private readonly FakeWhatsApp $state) {}

    public function provider(): Provider
    {
        return Provider::Fake;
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
        if ($this->state->whileSending !== null) {
            ($this->state->whileSending)();
        }
        if ($failure = $this->state->takeFailure()) {
            throw $failure;
        }

        $id = 'wamid.fake.'.Str::lower(Str::random(24));
        $this->state->sent[] = ['number' => $this->number->id, 'to' => $to, 'message' => $message, 'id' => $id, 'reply_to' => $replyToMessageId];

        return new SendResult($id);
    }

    public function markRead(string $messageId): void
    {
        $this->state->read[] = $messageId;
    }

    public function templates(?DateTimeInterface $deadline = null): array
    {
        $this->state->templateListings++;
        $this->state->templateDeadlines[] = $deadline === null ? null : (int) round(now()->diffInSeconds($deadline));
        if ($this->state->templatesFailure !== null) {
            throw $this->state->templatesFailure;
        }
        // a slow provider (FakeWhatsApp::$templatesTakeSeconds) runs out of the caller's time like the real adapters do
        if ($deadline !== null && now()->addSeconds($this->state->templatesTakeSeconds)->greaterThan($deadline)) {
            throw new ProviderRequestFailed('Ran out of time listing templates.', retryable: true);
        }

        return array_values($this->state->templates);
    }

    public function createTemplate(string $name, string $language, string $category, array $components): string
    {
        $this->state->templates[$name] = new Template($name, $language, 'pending', strtolower($category), $components, 'fake-'.$name);

        return 'fake-'.$name;
    }

    public function editTemplate(string $templateId, string $category, array $components): void
    {
        foreach ($this->state->templates as $name => $t) {
            if ($t->id === $templateId) {
                $this->state->templates[$name] = new Template($t->name, $t->language, 'pending', strtolower($category), $components, $t->id);

                return;
            }
        }

        throw new ProviderRequestFailed('No such template.', retryable: false, httpStatus: 404, providerCode: '100');
    }

    public function deleteTemplate(string $name): void
    {
        unset($this->state->templates[$name]);
    }

    public function downloadMedia(string $mediaId, ?int $maxBytes = null): MediaFile
    {
        if ($failure = $this->state->mediaFailure) {
            throw $failure;
        }
        $file = $this->state->media[$mediaId] ?? new MediaFile('image/jpeg', 'fake-bytes-'.$mediaId);
        if ($maxBytes !== null && $file->size() > $maxBytes) {
            throw new MediaTooLarge($file->size(), $maxBytes);
        }
        $this->state->downloads[] = $mediaId;
        if ($this->state->whileDownloading !== null) {
            ($this->state->whileDownloading)($mediaId);
        }

        return $file;
    }

    public function uploadMedia(string $mimeType, string $filename, mixed $body): string
    {
        if ($failure = $this->state->takeFailure()) {
            throw $failure;
        }
        $id = 'fake-media-'.Str::lower(Str::random(16));
        $this->state->uploads[] = ['number' => $this->number->id, 'id' => $id, 'mime' => $mimeType, 'filename' => $filename,
            'bytes' => is_string($body) ? $body : (string) stream_get_contents($body)];

        return $id;
    }

    public function numberInfo(): NumberInfo
    {
        if ($this->state->whileAskingNumberInfo !== null) {
            ($this->state->whileAskingNumberInfo)();
        }
        if ($this->state->numberInfoFailure !== null) {
            throw $this->state->numberInfoFailure;
        }

        return $this->state->numberInfo ?? new NumberInfo('+20 100 000 0000', 'Trik Test Store', 'GREEN', 'TIER_UNLIMITED', 'STANDARD', 'APPROVED', 'CONNECTED');
    }

    public function configureWebhook(string $url, string $secret): void
    {
        $this->state->webhooks[$this->number->id] = ['url' => $url, 'secret' => $secret];
    }
}
