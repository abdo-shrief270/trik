<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Meta;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Channels\Application\Contracts\MetaMessagingClient;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Domain\Meta\MetaPage;
use Modules\Channels\Domain\Meta\PrivateReplySent;

/**
 * The Graph API (Messenger Platform, and Instagram messaging through the Page). Tested with HTTP fakes only: untested
 * against the live API until Trik's Meta app has its messaging permissions approved. Every call carries
 * `appsecret_proof` (the token's HMAC with the app secret), so a leaked token alone can't be used from elsewhere.
 */
final class GraphMetaMessaging implements MetaMessagingClient
{
    private const array PAGE_FIELDS = ['messages', 'messaging_postbacks', 'message_echoes', 'message_reads', 'message_deliveries', 'message_reactions', 'feed'];

    public function exchangeCode(string $code): string
    {
        $query = ['client_id' => (string) config('channels.meta.app_id'), 'client_secret' => $this->secret(), 'code' => $code];
        if (is_string($redirect = config('channels.meta.redirect_uri')) && $redirect !== '') {
            $query['redirect_uri'] = $redirect;
        }
        $token = $this->call(fn (PendingRequest $h): Response => $h->get($this->url('oauth/access_token'), $query))['access_token'] ?? null;

        return is_string($token) && $token !== '' ? $token : throw new MetaRequestFailed('Meta did not return a token.', 'token-invalid');
    }

    public function pages(string $userToken): array
    {
        $json = $this->call(fn (PendingRequest $h): Response => $h->get($this->url('me/accounts'), $this->auth($userToken, [
            'fields' => 'id,name,access_token,instagram_business_account{id,username}', 'limit' => 100,
        ])));
        $pages = [];
        foreach ((array) ($json['data'] ?? []) as $p) {
            if (! is_array($p) || ! is_string($p['id'] ?? null) || ! is_string($p['access_token'] ?? null)) {
                continue;
            }
            $ig = is_array($p['instagram_business_account'] ?? null) ? $p['instagram_business_account'] : null;
            $pages[] = new MetaPage($p['id'], mb_substr((string) ($p['name'] ?? $p['id']), 0, 120), $p['access_token'],
                is_string($ig['id'] ?? null) ? $ig['id'] : null, is_string($ig['username'] ?? null) ? $ig['username'] : null);
        }

        return $pages;
    }

    public function subscribe(string $pageId, string $pageToken): void
    {
        $this->call(fn (PendingRequest $h): Response => $h->asForm()->post($this->url(rawurlencode($pageId).'/subscribed_apps'), $this->auth($pageToken, [
            'subscribed_fields' => implode(',', self::PAGE_FIELDS),
        ])));
    }

    public function unsubscribe(string $pageId, string $pageToken): void
    {
        $this->call(fn (PendingRequest $h): Response => $h->delete($this->url(rawurlencode($pageId).'/subscribed_apps').'?'.http_build_query($this->auth($pageToken))));
    }

    public function profile(string $kind, string $pageToken, string $personId): array
    {
        $fields = $kind === 'instagram' ? 'name,username' : 'first_name,last_name';
        $json = $this->call(fn (PendingRequest $h): Response => $h->get($this->url(rawurlencode($personId)), $this->auth($pageToken, ['fields' => $fields])));
        $name = $kind === 'instagram'
            ? ($json['name'] ?? null)
            : trim(((string) ($json['first_name'] ?? '')).' '.((string) ($json['last_name'] ?? '')));

        return [
            'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 120) : null,
            'username' => is_string($json['username'] ?? null) ? mb_substr($json['username'], 0, 120) : null,
        ];
    }

    public function send(string $kind, string $pageId, string $pageToken, string $recipientId, string $text, ?string $tag): string
    {
        $body = ['recipient' => ['id' => $recipientId], 'message' => ['text' => $text]];
        $body += $tag === 'human_agent' ? ['messaging_type' => 'MESSAGE_TAG', 'tag' => 'HUMAN_AGENT'] : ['messaging_type' => 'RESPONSE'];

        return $this->messageId($this->call(fn (PendingRequest $h): Response => $h->post($this->url(rawurlencode($pageId).'/messages').'?'.http_build_query($this->auth($pageToken)), $body)));
    }

    /**
     * Meta answers `{recipient_id, message_id}`: the recipient is the commenter's id on the account (the Page-scoped id
     * on Facebook), kept so their later comments find their Messenger person. Untested against the live API.
     */
    public function privateReply(string $kind, string $pageId, string $pageToken, string $commentId, string $text): PrivateReplySent
    {
        $body = ['recipient' => ['comment_id' => $commentId], 'message' => ['text' => $text]];
        $answer = $this->call(fn (PendingRequest $h): Response => $h->post($this->url(rawurlencode($pageId).'/messages').'?'.http_build_query($this->auth($pageToken)), $body));
        $recipient = $answer['recipient_id'] ?? null;
        $recipient = is_string($recipient) || is_int($recipient) ? (string) $recipient : null;

        return new PrivateReplySent($this->messageId($answer), $recipient !== null && preg_match('/^[0-9A-Za-z_-]{1,128}$/', $recipient) === 1 ? $recipient : null);
    }

    public function publicReply(string $kind, string $pageToken, string $commentId, string $text): string
    {
        $edge = $kind === 'instagram' ? 'replies' : 'comments';
        $id = $this->call(fn (PendingRequest $h): Response => $h->asForm()->post($this->url(rawurlencode($commentId).'/'.$edge), $this->auth($pageToken, ['message' => $text])))['id'] ?? null;

        // a success without the id: the reply may well be on the post
        return is_string($id) && $id !== '' ? $id : throw new MetaRequestFailed('Meta did not return the reply.', outcomeUnknown: true);
    }

    public function hideComment(string $kind, string $pageToken, string $commentId, bool $hidden): void
    {
        $field = $kind === 'instagram' ? 'hide' : 'is_hidden';
        $this->call(fn (PendingRequest $h): Response => $h->asForm()->post($this->url(rawurlencode($commentId)), $this->auth($pageToken, [$field => $hidden ? 'true' : 'false'])));
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     * @return array<string, mixed>
     */
    private function call(callable $request): array
    {
        try {
            $response = $request(Http::acceptJson()->timeout(15)->connectTimeout(5));
        } catch (ConnectionException $e) {
            // never reached Meta (no DNS, refused, the connection timed out): safe to try again. Anything later (a read
            // timeout, a dropped answer) Meta may have carried out: `meta-no-answer`, which a send never repeats.
            $connect = preg_match('/cURL error (6|7):|Connection timed out after/i', $e->getMessage()) === 1;
            throw new MetaRequestFailed('Meta did not answer.', $connect ? 'meta-unavailable' : 'meta-no-answer', true);
        }
        /** @var array<string, mixed> $json */
        $json = is_array($response->json()) ? $response->json() : [];
        if ($response->successful()) {
            return $json;
        }
        $error = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = (int) ($error['code'] ?? 0);
        $sub = (int) ($error['error_subcode'] ?? 0);
        $message = mb_substr(is_string($error['message'] ?? null) ? $error['message'] : 'Meta refused the request.', 0, 300);

        throw match (true) {
            $code === 190 || $code === 102 => new MetaRequestFailed($message, 'token-invalid'),
            $code === 10 && $sub === 2018278, $sub === 2534022 => new MetaRequestFailed($message, 'window-closed'),
            $code === 551 || $sub === 2018001 || $sub === 2018108 || $sub === 2534014 => new MetaRequestFailed($message, 'recipient-unavailable'),
            in_array($code, [4, 17, 32, 613], true) || $response->status() === 429 => new MetaRequestFailed($message, 'rate-limited', true),
            // Meta failed after it got the request: it may have carried it out
            $response->serverError() => new MetaRequestFailed($message, 'meta-unavailable', true, outcomeUnknown: true),
            default => new MetaRequestFailed($message),
        };
    }

    /** @param array<string, mixed> $json */
    private function messageId(array $json): string
    {
        $id = $json['message_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : throw new MetaRequestFailed('Meta did not return the message id.');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function auth(string $token, array $params = []): array
    {
        return [...$params, 'access_token' => $token, 'appsecret_proof' => hash_hmac('sha256', $token, $this->secret())];
    }

    private function url(string $path): string
    {
        return config('channels.meta.graph_url').'/'.config('channels.meta.graph_version').'/'.$path;
    }

    private function secret(): string
    {
        $secret = (string) config('channels.meta.app_secret', '');

        return $secret !== '' ? $secret : throw new MetaRequestFailed('The Meta app secret is not configured.', 'meta-not-configured');
    }
}
