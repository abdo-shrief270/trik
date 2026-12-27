<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Contracts;

use DateTimeInterface;
use Modules\WhatsApp\Application\Exceptions\MediaTooLarge;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Exceptions\UnsupportedCapability;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\MediaFile;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\SendResult;
use Modules\WhatsApp\Domain\Template;

/**
 * Everything Trik does with WhatsApp for one connected number.
 * One adapter per provider (360dialog now, Meta Cloud API later); all of them
 * pass the same contract tests (modules/WhatsApp/tests/Feature/ProviderContractTest.php).
 *
 * Methods for optional features throw UnsupportedCapability when capabilities() lacks them.
 * Remote failures throw ProviderRequestFailed, which says whether a retry can help.
 *
 * @throws ProviderRequestFailed
 * @throws UnsupportedCapability
 */
interface WhatsAppProvider
{
    public function provider(): Provider;

    /** @return list<Capability> */
    public function capabilities(): array;

    public function supports(Capability $capability): bool;

    /** @param string|null $rowId Trik's id of the message: Meta gives it back with every status (SendTag) */
    public function send(PhoneNumber $to, OutgoingMessage $message, ?string $replyToMessageId = null, ?string $rowId = null): SendResult;

    public function markRead(string $messageId): void;

    /**
     * The number's (its WABA's) templates, every page the provider has, up to a cap.
     *
     * @param  DateTimeInterface|null  $deadline  stop asking at this instant and throw ProviderRequestFailed (retryable):
     *                                            a send checks templates under Idempotency's lock, so it can't wait long
     * @return list<Template>
     */
    public function templates(?DateTimeInterface $deadline = null): array;

    /**
     * @param  list<array<string, mixed>>  $components
     * @return string the provider's template id (or name when it has no ids)
     */
    public function createTemplate(string $name, string $language, string $category, array $components): string;

    /**
     * Changes a submitted template in place and sends it for review again (Capability::TemplateEdits; #52). Meta allows
     * it for rejected, paused and approved templates (approved: once a day, 10 times a month).
     *
     * @param  list<array<string, mixed>>  $components
     */
    public function editTemplate(string $templateId, string $category, array $components): void;

    public function deleteTemplate(string $name): void;

    /**
     * An inbound message's file. The provider's media id works for a limited time (Meta: 30 days; its download URL
     * 5 minutes, so it is fetched fresh each time); an expired one is a non-retryable ProviderRequestFailed.
     *
     * @param  int|null  $maxBytes  refuse a larger file before downloading it (MediaTooLarge)
     *
     * @throws MediaTooLarge
     */
    public function downloadMedia(string $mediaId, ?int $maxBytes = null): MediaFile;

    /**
     * Uploads a file to the provider for sending (#65) and returns its media id (Meta keeps it 30 days).
     *
     * @param  resource|string  $body
     */
    public function uploadMedia(string $mimeType, string $filename, mixed $body): string;

    public function numberInfo(): NumberInfo;

    /** Points the provider's webhook for this number at Trik, with a shared secret header. */
    public function configureWebhook(string $url, string $secret): void;
}
