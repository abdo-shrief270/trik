<?php

declare(strict_types=1);

namespace Modules\Channels\Application\Contracts;

use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Domain\Meta\MetaPage;
use Modules\Channels\Domain\Meta\PrivateReplySent;

/**
 * Everything Trik asks Meta for Messenger and Instagram (WP26), through Trik's Meta app. `FakeMetaMessaging` never
 * leaves Trik (tests, local, the System Lab); `GraphMetaMessaging` is the Graph API adapter, tested with HTTP fakes only
 * (untested against the live API). Every method throws MetaRequestFailed.
 *
 * `$kind` is `messenger` or `instagram`: both send through the Page (`/{page-id}/messages`) with its token.
 */
interface MetaMessagingClient
{
    /** Facebook Login for Business: the code for a user token. @throws MetaRequestFailed */
    public function exchangeCode(string $code): string;

    /** @return list<MetaPage> the Pages the user granted, with their tokens @throws MetaRequestFailed */
    public function pages(string $userToken): array;

    /** Subscribes Trik's app to the Page's messages and feed (and its Instagram account's). @throws MetaRequestFailed */
    public function subscribe(string $pageId, string $pageToken): void;

    /** Best effort, on disconnect. @throws MetaRequestFailed */
    public function unsubscribe(string $pageId, string $pageToken): void;

    /** @return array{name: string|null, username: string|null} @throws MetaRequestFailed */
    public function profile(string $kind, string $pageToken, string $personId): array;

    /** @return string the message id @throws MetaRequestFailed */
    public function send(string $kind, string $pageId, string $pageToken, string $recipientId, string $text, ?string $tag): string;

    /**
     * One private message to a comment's author (#254): the message id and, when Meta names it, the recipient's id on
     * the account (a Facebook commenter's Page-scoped id). @throws MetaRequestFailed
     */
    public function privateReply(string $kind, string $pageId, string $pageToken, string $commentId, string $text): PrivateReplySent;

    /** @return string the reply's comment id @throws MetaRequestFailed */
    public function publicReply(string $kind, string $pageToken, string $commentId, string $text): string;

    /** @throws MetaRequestFailed */
    public function hideComment(string $kind, string $pageToken, string $commentId, bool $hidden): void;
}
