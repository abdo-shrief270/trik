<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Messages;

use InvalidArgumentException;

/** An emoji on one of the customer's messages (#65); an empty emoji takes the reaction back. */
final readonly class ReactionMessage implements OutgoingMessage
{
    /** @param string $messageId the provider's id of the message reacted to */
    public function __construct(public string $messageId, public string $emoji)
    {
        if ($messageId === '' || strlen($messageId) > 128) {
            throw new InvalidArgumentException('A reaction needs the message it is for.');
        }
        // one emoji (a grapheme: skin tones and flags are several code points), or none to remove it
        if ($emoji !== '' && (mb_strlen($emoji) > 10 || preg_match('/^\X$/u', $emoji) !== 1 || preg_match('/[\p{L}\p{N}\s]/u', $emoji) === 1)) {
            throw new InvalidArgumentException('A reaction is one emoji.');
        }
    }

    public function type(): string
    {
        return 'reaction';
    }
}
