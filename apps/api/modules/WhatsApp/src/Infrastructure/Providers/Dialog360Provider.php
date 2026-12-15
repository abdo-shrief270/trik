<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Exceptions\UnsupportedCapability;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\MediaFile;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Domain\Provider;

/**
 * 360dialog Cloud API (waba-v2). Each connected number (channel) has its own API key.
 * https://docs.360dialog.com/docs/messaging-api
 */
final class Dialog360Provider extends CloudApiProvider
{
    public const WEBHOOK_SECRET_HEADER = 'X-Trik-Webhook-Secret';

    private const int TEMPLATES_PAGE = 1000;

    /** 6 pages of 1,000: the 6,000 templates Meta allows a WABA (verified businesses), as MetaCloudProvider. */
    private const int MAX_TEMPLATE_PAGES = 6;

    public function provider(): Provider
    {
        return Provider::Dialog360;
    }

    public function capabilities(): array
    {
        return [
            Capability::Templates,
            Capability::Media,
            Capability::InteractiveMessages,
            Capability::MarkRead,
            Capability::ConfigureWebhook,
        ];
    }

    /**
     * Pages through the channel's templates with `limit`/`offset` (1,000 a page; the reply's `total` says how many
     * there are), up to MAX_TEMPLATE_PAGES pages, and before the deadline (as MetaCloudProvider).
     * https://docs.360dialog.com/docs/resources/templates
     */
    public function templates(?DateTimeInterface $deadline = null): array
    {
        $this->guard(Capability::Templates);
        $templates = [];
        $offset = 0;

        for ($page = 0; $page < self::MAX_TEMPLATE_PAGES; $page++) {
            $body = $this->request('get', '/v1/configs/templates', ['limit' => self::TEMPLATES_PAGE, 'offset' => $offset], $deadline);
            $rows = $body['waba_templates'] ?? [];
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
            foreach ($rows as $row) {
                $templates[] = TemplateMapper::fromCloudApi($row);
            }

            $offset += count($rows);
            $total = $body['total'] ?? null;
            // the last page: empty, or everything counted; a short page only ends it when `total` is absent
            // (360dialog may cap a page below the limit asked for)
            if ($rows === [] || (is_int($total) ? $offset >= $total : count($rows) < self::TEMPLATES_PAGE)) {
                break;
            }
        }

        return $templates;
    }

    public function createTemplate(string $name, string $language, string $category, array $components): string
    {
        $this->guard(Capability::Templates);
        $response = $this->request('post', '/v1/configs/templates', compact('name', 'language', 'category', 'components'));
        $id = $response['id'] ?? $name;

        return is_scalar($id) ? (string) $id : $name;
    }

    /** 360dialog's API has no template edit: submit a new name instead. */
    public function editTemplate(string $templateId, string $category, array $components): void
    {
        throw UnsupportedCapability::for($this->provider(), Capability::TemplateEdits);
    }

    public function deleteTemplate(string $name): void
    {
        $this->guard(Capability::Templates);
        $this->request('delete', '/v1/configs/templates/'.rawurlencode($name));
    }

    public function downloadMedia(string $mediaId): MediaFile
    {
        $this->guard(Capability::Media);
        $meta = $this->request('get', '/'.rawurlencode($mediaId));
        $url = $meta['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw new ProviderRequestFailed("No download URL for media {$mediaId}.", retryable: false);
        }

        // 360dialog proxies Meta's media host: same path and query, on the 360dialog host, with the API key.
        $parts = parse_url($url);
        $proxied = rtrim($this->baseUrl(), '/').($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $response = $this->http->withHeaders($this->authHeaders())->timeout(60)->get($proxied);

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $mime = $meta['mime_type'] ?? $response->header('Content-Type');

        return new MediaFile(is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream', $response->body());
    }

    public function numberInfo(): NumberInfo
    {
        throw UnsupportedCapability::for($this->provider(), Capability::NumberInfo);
    }

    public function configureWebhook(string $url, string $secret): void
    {
        $this->guard(Capability::ConfigureWebhook);
        $this->request('post', '/v1/configs/webhook', ['url' => $url, 'headers' => [self::WEBHOOK_SECRET_HEADER => $secret]]);
    }

    protected function client(): PendingRequest
    {
        return $this->base($this->http->baseUrl($this->baseUrl())->withHeaders($this->authHeaders()));
    }

    protected function messagesPath(): string
    {
        return '/messages';
    }

    /** @return array<string, string> */
    private function authHeaders(): array
    {
        return ['D360-API-KEY' => $this->number->credential('api_key')];
    }

    private function baseUrl(): string
    {
        return (string) config('whatsapp.providers.360dialog.base_url', 'https://waba-v2.360dialog.io');
    }
}
