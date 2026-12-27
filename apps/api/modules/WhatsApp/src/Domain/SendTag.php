<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain;

/**
 * What Trik sends along with a message to Meta and gets back with every status of it (`biz_opaque_callback_data`): the id of its row
 * (`whatsapp_messages` or `whatsapp_broadcast_sends`). So a status finds its message also when the answer to the send, which has Meta's id, never came.
 * Not a secret, and nothing about the customer. The Go dispatcher writes the same (`services/internal/dispatch`, held to
 * `packages/contracts/fixtures/whatsapp.send_batch.v1.json`).
 */
final class SendTag
{
    /** The status webhook of other platforms on the number may carry something of theirs. */
    private const string PREFIX = 'trik:';

    public static function of(string $rowId): string
    {
        return self::PREFIX.$rowId;
    }

    /** The row's id; null when it isn't ours. */
    public static function read(mixed $tag): ?string
    {
        return is_string($tag) && preg_match('/^'.self::PREFIX.'([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\z/', $tag, $m) === 1 ? $m[1] : null;
    }
}
