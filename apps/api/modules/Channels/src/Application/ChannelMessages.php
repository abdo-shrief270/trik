<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;
use Modules\Channels\Infrastructure\Models\ChannelMessage;

/** A Messenger, Instagram or website chat person's messages, newest first (the inbox's message list). */
final class ChannelMessages
{
    /** Cursor columns and their types, for CursorPage::cursor() (the same as WhatsApp's). */
    public const CURSOR = ['created_at' => 'datetime', 'id' => 'uuid'];

    /** @return CursorPaginator<int, array<string, mixed>> */
    public function forIdentity(string $identityId, int $perPage, ?Cursor $cursor = null): CursorPaginator
    {
        $page = ChannelMessage::query()->where('identity_id', $identityId)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate($perPage, cursor: $cursor);

        /** @var CursorPaginator<int, array<string, mixed>> */
        return $page->through(fn (ChannelMessage $m): array => $m->toApi());
    }
}
