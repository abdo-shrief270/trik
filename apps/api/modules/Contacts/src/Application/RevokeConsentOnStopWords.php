<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Domain\StopWords;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Domain\Direction;

/**
 * A customer who writes a stop word (StopWords) opts out of every broadcast at once (#127): their WhatsApp marketing
 * AND utility consent are revoked, with source `stop_word`. No reply is sent. Messages about the customer's own orders
 * (the confirmation, an address request, shipping updates) are not broadcasts and still go out.
 *
 * Runs inside the transaction that logs the messages (MessagesLogged's documented in-transaction listener): no query
 * at all for a batch without a stop word, one statement per purpose for a batch with any number of them (contacts created when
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
            $phones = array_map('strval', array_keys($phones));
            // every purpose is revoked here: an erased customer's tombstone could add nothing, so no lookup for it
            foreach (ConsentPurpose::cases() as $purpose) {
                $this->consents->revokePhones($phones, $purpose, ConsentSource::StopWord, tombstones: false);
            }
        }
    }
}
