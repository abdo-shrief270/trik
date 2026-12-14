<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Domain\StopWords;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Domain\Direction;

/**
 * A customer who writes a stop word (StopWords) opts out of marketing at once (#127): their WhatsApp marketing
 * consent is revoked, with source `stop_word`. No reply is sent.
 *
 * Runs inside the transaction that logs the messages (MessagesLogged's documented in-transaction listener): no query
 * at all for a batch without a stop word, one statement for a batch with any number of them (contacts created when
 * new, already revoked ones left alone). Redeliveries never reach it (the drain drops them), and a repeated stop word
 * writes nothing. Lab workspaces work the same (they never call WhatsApp anyway).
 */
final class RevokeConsentOnStopWords
{
    /** Message types whose text the customer chose: typed text and quick-reply buttons, never media captions. */
    private const TYPES = ['text', 'button', 'interactive'];

    public function __construct(private readonly ContactConsents $consents) {}

    public function handle(MessagesLogged $event): void
    {
        $phones = [];
        foreach ($event->messages as $m) {
            if ($m->direction === Direction::Inbound && in_array($m->type, self::TYPES, true) && StopWords::matches($m->preview)) {
                $phones[$m->contactPhone] = true;
            }
        }

        if ($phones !== []) {
            $this->consents->revokePhones(array_map('strval', array_keys($phones)), ConsentPurpose::Marketing, ConsentSource::StopWord);
        }
    }
}
