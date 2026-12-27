<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Exceptions\UnsupportedCapability;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\SendTag;

/**
 * Meta Cloud API: through Trik's own Meta app (after Tech Provider approval, #336; the access token is the business
 * integration token), or the seller's own (OwnMetaApp; a system user's token, sent with `appsecret_proof`).
 * externalId is the phone_number_id.
 */
final class MetaCloudProvider extends CloudApiProvider
{
    /** 24 pages of 250 = 6,000: the most templates Meta allows a WABA (verified businesses). */
    private const int MAX_TEMPLATE_PAGES = 24;

    public function provider(): Provider
    {
        return Provider::MetaCloud;
    }

    public function capabilities(): array
    {
        return [
            Capability::Templates,
            Capability::Media,
            Capability::InteractiveMessages,
            Capability::MarkRead,
            Capability::NumberInfo,
            Capability::TemplateEdits,
        ];
    }

    /** https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/status: "Only included if message sent with biz_opaque_callback_data". */
    protected function tag(string $rowId): array
    {
        return ['biz_opaque_callback_data' => SendTag::of($rowId)];
    }

    /**
     * Pages through the WABA's templates (250 a page, Graph cursor paging), up to MAX_TEMPLATE_PAGES pages, and
     * before the deadline (a page that would start after it isn't asked for: the listing fails, retryable).
     */
    public function templates(?DateTimeInterface $deadline = null): array
    {
        $this->guard(Capability::Templates);
        $templates = [];
        $after = null;

        for ($page = 0; $page < self::MAX_TEMPLATE_PAGES; $page++) {
            $body = $this->request('get', '/'.$this->waba().'/message_templates', array_filter([
                'limit' => 250,
                'fields' => 'id,name,language,status,category,components',
                'after' => $after,
            ]), $deadline);
            $rows = $body['data'] ?? [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (is_array($row)) {
                    $templates[] = TemplateMapper::fromCloudApi($row);
                }
            }

            // the last page has no `next` (https://developers.facebook.com/docs/graph-api/results)
            $after = data_get($body, 'paging.cursors.after');
            if (data_get($body, 'paging.next') === null || ! is_string($after) || $after === '') {
                break;
            }
        }

        return $templates;
    }

    public function createTemplate(string $name, string $language, string $category, array $components): string
    {
        $this->guard(Capability::Templates);
        $id = $this->request('post', '/'.$this->waba().'/message_templates', compact('name', 'language', 'category', 'components'))['id'] ?? null;

        if (! is_scalar($id)) {
            throw new ProviderRequestFailed('Template created but no id returned.', retryable: false);
        }

        return (string) $id;
    }

    public function editTemplate(string $templateId, string $category, array $components): void
    {
        $this->guard(Capability::TemplateEdits);
        if (preg_match('/^\d{1,25}$/', $templateId) !== 1) {
            throw new ProviderRequestFailed('Not a Meta template id.', retryable: false);
        }
        $this->request('post', '/'.$templateId, ['category' => $category, 'components' => $components]);
    }

    public function deleteTemplate(string $name): void
    {
        $this->guard(Capability::Templates);
        $this->request('delete', '/'.$this->waba().'/message_templates', ['name' => $name]);
    }

    public function numberInfo(): NumberInfo
    {
        $info = $this->request('get', '/'.$this->number->externalId, [
            'fields' => 'display_phone_number,verified_name,quality_rating,messaging_limit_tier,throughput,name_status,status',
        ]);
        $string = fn (mixed $v): ?string => is_scalar($v) && (string) $v !== '' ? (string) $v : null;

        return new NumberInfo(
            (string) ($info['display_phone_number'] ?? ''),
            $string($info['verified_name'] ?? null),
            $string($info['quality_rating'] ?? null),
            $string($info['messaging_limit_tier'] ?? null),
            $string(data_get($info, 'throughput.level')),
            $string($info['name_status'] ?? null),
            $string($info['status'] ?? null),
        );
    }

    public function configureWebhook(string $url, string $secret): void
    {
        // Meta webhooks are set once per app in the Meta dashboard, not per number.
        throw UnsupportedCapability::for($this->provider(), Capability::ConfigureWebhook);
    }

    protected function client(): PendingRequest
    {
        $base = rtrim((string) config('whatsapp.providers.meta_cloud.graph_url', 'https://graph.facebook.com'), '/')
            .'/'.config('whatsapp.providers.meta_cloud.graph_version', 'v24.0');

        $request = $this->http->baseUrl($base)->withToken($this->number->credential('access_token'));
        $proof = $this->number->credentials['appsecret_proof'] ?? '';

        return $this->base($proof === '' ? $request : $request->withQueryParameters(['appsecret_proof' => $proof]));
    }

    /** Meta quotes a malformed token in its message, which is kept on the message and the number: never the token itself. */
    protected function failure(Response $response): ProviderRequestFailed
    {
        $e = parent::failure($response);
        $token = $this->number->credentials['access_token'] ?? '';
        if ($token === '' || ! str_contains($e->getMessage(), $token)) {
            return $e;
        }

        return new ProviderRequestFailed(str_replace($token, '[hidden]', $e->getMessage()), $e->retryable, $e->httpStatus, $e->providerCode, null, $e->retryAfter, $e->mayHaveArrived);
    }

    protected function messagesPath(): string
    {
        return '/'.$this->number->externalId.'/messages';
    }

    protected function mediaPath(): string
    {
        return '/'.$this->number->externalId.'/media';
    }

    /**
     * Meta's own media host only (lookaside.fbsbx.com and its CDNs), over https: the access token goes with the request,
     * so a URL anywhere else (a tampered or unexpected lookup answer) is never fetched.
     *
     * @param  array<string, mixed>  $options
     */
    protected function mediaDownload(string $url, array $options): Response
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])
            || preg_match('/(^|\.)(fbsbx\.com|facebook\.com|fbcdn\.net|whatsapp\.net)\z/', $host) !== 1) {
            throw new ProviderRequestFailed('The media URL Meta returned is not on Meta\'s media host.', retryable: false);
        }

        return $this->http->withToken($this->number->credential('access_token'))->withOptions($options)->timeout(60)->connectTimeout(5)->get($url);
    }

    private function waba(): string
    {
        return $this->number->wabaId ?? throw new InvalidArgumentException('Meta numbers need a WABA id.');
    }
}
