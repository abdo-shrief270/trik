<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Domain\QuickReplyText;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\QuickReply;
use Modules\Orders\Application\OrderReader;
use Modules\Workspaces\Application\WorkspaceLocale;

/** Fills a quick reply in for a conversation's customer (#64), from their contact and their latest order. */
final class QuickReplies
{
    public function __construct(private readonly ContactDirectory $contacts, private readonly OrderReader $orders) {}

    /** @return array{text: string, language: string, variables: array<string, string|null>, missing: list<string>} */
    public function render(QuickReply $reply, Conversation $conversation, string $language): array
    {
        // Messenger and Instagram (WP26): their own window, the human agent tag included; the website chat is always open
        $window = $conversation->channel === 'whatsapp' ? null : ConversationPresenter::channelWindow($conversation);
        $open = $window === null ? $conversation->window()->allowsFreeForm() : ($window['open'] === true || $window['human_agent_until'] !== null);
        if (! $open) {
            throw Problem::conflict('window-closed', 'The customer last wrote more than 24 hours ago. Only a template can be sent until they write again.');
        }

        // the asked language, or the other body when that one is empty
        if ($language === 'en') {
            $language = $reply->body_en !== null ? 'en' : 'ar';
        } else {
            $language = $reply->body_ar !== null ? 'ar' : 'en';
        }
        $body = (string) ($language === 'en' ? $reply->body_en : $reply->body_ar);
        $variables = $this->variables($conversation, $language, QuickReplyText::variablesIn($body));
        $rendered = QuickReplyText::render($body, $variables);

        // a use: counted without touching updated_at (the reply itself did not change)
        DB::table('inbox_quick_replies')->where('id', $reply->id)->update(['usage_count' => DB::raw('usage_count + 1'), 'last_used_at' => now()]);

        return ['text' => $rendered['text'], 'language' => $language, 'variables' => $variables, 'missing' => $rendered['missing']];
    }

    /**
     * Only what the body uses is looked up (an order query only when it needs one).
     *
     * @param  list<string>  $used
     * @return array<string, string|null>
     */
    private function variables(Conversation $conversation, string $language, array $used): array
    {
        $values = array_fill_keys(QuickReplyText::VARIABLES, null);

        $contactId = app(ConversationCustomer::class)->of($conversation);
        if (in_array('customer_name', $used, true)) {
            $name = $contactId === null ? null : ($this->contacts->find([$contactId])[$contactId]['name'] ?? null);
            $values['customer_name'] = $name === null || trim($name) === '' ? null : trim($name);
        }

        if (array_intersect(['order_number', 'order_total', 'tracking_link'], $used) !== []) {
            $order = $contactId === null ? null : $this->orders->latestForContact($contactId);
            if ($order !== null) {
                $values['order_number'] = $order->number;
                $values['order_total'] = WorkspaceLocale::money($order->total, $order->currency, $language);
                $values['tracking_link'] = $order->trackingUrl ?? $order->trackingNumber;
            }
        }

        return $values;
    }
}
