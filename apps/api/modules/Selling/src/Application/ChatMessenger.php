<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\ConversationReader;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\PhoneNumber;

/**
 * Sends selling messages to a customer, from the number they last wrote to. Free-form messages only inside the 24-hour
 * window; a template (back-in-stock alerts) any time. Sending goes through WhatsApp's SendMessage (queued, logged in the
 * conversation, the lab fence kept).
 */
final class ChatMessenger
{
    public function __construct(
        private readonly ConversationReader $conversations,
        private readonly NumberDirectory $numbers,
        private readonly SendMessage $send,
        private readonly ContactDirectory $contacts,
    ) {}

    /** @return array{open: bool, number_id: string|null, phone: string|null} */
    public function channel(string $contactId): array
    {
        $window = $this->conversations->windowForContact($contactId);
        $phone = $this->contacts->find([$contactId])[$contactId]['phone'] ?? null;
        $number = $window['number_id'] !== null && $this->numbers->isActive($window['number_id']) ? $window['number_id'] : null;

        return ['open' => $window['open'] && $number !== null, 'number_id' => $number, 'phone' => $phone];
    }

    /**
     * Sends now or refuses: for a person pressing a button (409 `window-closed`, `number-unavailable`).
     *
     * @param  list<OutgoingMessage>  $messages
     * @return list<string> the messages' ids
     */
    public function sendOrFail(string $contactId, array $messages, ?string $actorId): array
    {
        $c = $this->channel($contactId);
        if ($c['number_id'] === null || $c['phone'] === null) {
            throw Problem::conflict('number-unavailable', 'This customer has no conversation on a connected number.');
        }
        if (! $c['open']) {
            throw Problem::conflict('window-closed', 'The customer last wrote more than 24 hours ago: only a template can be sent now.');
        }
        $ids = [];
        foreach ($messages as $m) {
            $ids[] = $this->send->fromNumber($c['number_id'], PhoneNumber::fromString($c['phone']), $m, null, $actorId)->id;
        }

        return $ids;
    }

    /**
     * Sends when possible, for automatic messages (receipts, replies to a tap): null when the window is closed or there
     * is no number; `$template` is used instead outside the window when given.
     *
     * @param  list<OutgoingMessage>  $messages
     * @return list<string>|null
     */
    public function sendIfOpen(string $contactId, array $messages, ?OutgoingMessage $template = null): ?array
    {
        $c = $this->channel($contactId);
        if ($c['number_id'] === null || $c['phone'] === null) {
            return null;
        }
        if (! $c['open']) {
            $messages = $template === null ? [] : [$template];
        }
        if ($messages === []) {
            return null;
        }
        $ids = [];
        foreach ($messages as $m) {
            $ids[] = $this->send->fromNumber($c['number_id'], PhoneNumber::fromString($c['phone']), $m, null, null, true)->id;
        }

        return $ids;
    }
}
