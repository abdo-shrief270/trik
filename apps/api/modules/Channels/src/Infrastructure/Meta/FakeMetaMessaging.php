<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Meta;

use Closure;
use Modules\Channels\Application\Contracts\MetaMessagingClient;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Domain\Meta\MetaPage;
use Modules\Channels\Domain\Meta\PrivateReplySent;

/**
 * Meta without Meta: deterministic answers, nothing leaves Trik (tests, local development, the System Lab). It records
 * what was asked in `calls`, for tests. Bound per request (scoped), so nothing carries over under Octane.
 *
 * Failures on purpose: a code `fake-invalid` (token-invalid), text containing `[fail]` (meta-error), `[retry]`
 * (rate-limited, retryable), `[window]` (window-closed), `[timeout]` (meta-no-answer: sent, no answer), `[5xx]`
 * (meta-unavailable after Meta got it: outcome unknown); a recipient or comment id `unavailable` (recipient-unavailable).
 */
final class FakeMetaMessaging implements MetaMessagingClient
{
    /** @var list<array{method: string, args: array<int, mixed>}> */
    public array $calls = [];

    /** Tests: runs inside publicReply(), before it answers (a second person replying while Meta is being asked). */
    public ?Closure $whilePublicReplying = null;

    /**
     * Tests: the recipient id Meta names in its answer to a private reply, by comment id (a Facebook commenter's
     * Page-scoped id); none when not set, as when Meta leaves it out.
     *
     * @var array<string, string>
     */
    public array $privateReplyRecipients = [];

    public function exchangeCode(string $code): string
    {
        $this->calls[] = ['method' => 'exchangeCode', 'args' => [$code]];
        if ($code === 'fake-invalid' || $code === '') {
            throw new MetaRequestFailed('The login code was not accepted.', 'token-invalid');
        }

        return 'fake-user-token-'.substr(hash('sha256', $code), 0, 16);
    }

    public function pages(string $userToken): array
    {
        $this->calls[] = ['method' => 'pages', 'args' => []];
        $seed = substr(hash('sha256', $userToken), 0, 10);
        $n = (string) hexdec(substr($seed, 0, 7));

        return [
            new MetaPage('1'.$n.'1', 'Fake Page '.$seed, 'fake-page-token-'.$seed.'-1', '178'.$n.'1', 'fake_shop_'.$seed),
            new MetaPage('1'.$n.'2', 'Fake Page without Instagram', 'fake-page-token-'.$seed.'-2', null, null),
        ];
    }

    public function subscribe(string $pageId, string $pageToken): void
    {
        $this->calls[] = ['method' => 'subscribe', 'args' => [$pageId]];
    }

    public function unsubscribe(string $pageId, string $pageToken): void
    {
        $this->calls[] = ['method' => 'unsubscribe', 'args' => [$pageId]];
    }

    public function profile(string $kind, string $pageToken, string $personId): array
    {
        $this->calls[] = ['method' => 'profile', 'args' => [$kind, $personId]];

        return $kind === 'instagram'
            ? ['name' => 'IG '.substr($personId, -4), 'username' => 'customer_'.substr($personId, -4)]
            : ['name' => 'Messenger '.substr($personId, -4), 'username' => null];
    }

    public function send(string $kind, string $pageId, string $pageToken, string $recipientId, string $text, ?string $tag): string
    {
        $this->calls[] = ['method' => 'send', 'args' => [$kind, $pageId, $recipientId, $text, $tag]];
        $this->failOn($text, $recipientId);

        return 'm_fake_'.substr(hash('sha256', $pageId.$recipientId.$text.count($this->calls)), 0, 24);
    }

    public function privateReply(string $kind, string $pageId, string $pageToken, string $commentId, string $text): PrivateReplySent
    {
        $this->calls[] = ['method' => 'privateReply', 'args' => [$kind, $pageId, $commentId, $text]];
        $this->failOn($text, $commentId);

        return new PrivateReplySent('m_fake_private_'.substr(hash('sha256', $commentId), 0, 20), $this->privateReplyRecipients[$commentId] ?? null);
    }

    public function publicReply(string $kind, string $pageToken, string $commentId, string $text): string
    {
        $this->calls[] = ['method' => 'publicReply', 'args' => [$kind, $commentId, $text]];
        $hook = $this->whilePublicReplying;
        $this->whilePublicReplying = null;
        if ($hook !== null) {
            $hook();
        }
        $this->failOn($text, $commentId);

        return 'fake_reply_'.substr(hash('sha256', $commentId.$text), 0, 20);
    }

    public function hideComment(string $kind, string $pageToken, string $commentId, bool $hidden): void
    {
        $this->calls[] = ['method' => 'hideComment', 'args' => [$kind, $commentId, $hidden]];
        $this->failOn('', $commentId);
    }

    /** @return list<array<int, mixed>> the arguments of each call to $method */
    public function callsTo(string $method): array
    {
        return array_values(array_map(fn (array $c): array => $c['args'], array_filter($this->calls, fn (array $c): bool => $c['method'] === $method)));
    }

    private function failOn(string $text, string $target): void
    {
        match (true) {
            $target === 'unavailable' => throw new MetaRequestFailed('This person is not available right now.', 'recipient-unavailable'),
            str_contains($text, '[fail]') => throw new MetaRequestFailed('Meta refused the message.'),
            str_contains($text, '[retry]') => throw new MetaRequestFailed('Meta asked to slow down.', 'rate-limited', true),
            str_contains($text, '[window]') => throw new MetaRequestFailed('Outside the allowed window.', 'window-closed'),
            str_contains($text, '[timeout]') => throw new MetaRequestFailed('Meta did not answer.', 'meta-no-answer', true),
            str_contains($text, '[5xx]') => throw new MetaRequestFailed('Meta failed.', 'meta-unavailable', true, outcomeUnknown: true),
            default => null,
        };
    }
}
