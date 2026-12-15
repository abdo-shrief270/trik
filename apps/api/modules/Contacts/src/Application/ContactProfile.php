<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Privacy\PersonalDataMask;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentRules;
use Modules\Contacts\Domain\ValueTier;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\CustomerValue;
use Modules\Orders\Application\CustomerValues;

/**
 * The unified customer profile (#73): the contact's fields and custom attributes, first and last seen, block (#72),
 * risk flags (#79), conversations, customer value (#74) and consent. Five queries whatever the history: the schema,
 * conversations, the order aggregate, consent, and the risk settings when an open order is scored. The phone and email
 * are masked for people without contacts.pii.view (#85): every profile response (show, edits, block, flag, the inbox
 * side panel) comes through here.
 */
final class ContactProfile
{
    public function __construct(
        private readonly ContactAttributes $attributes,
        private readonly ConversationReader $conversations,
        private readonly CustomerValues $values,
        private readonly ContactFlags $flags,
        private readonly ContactConsents $consents,
    ) {}

    /**
     * The profile of a contact by id, for other modules (the inbox panel); null when not in this workspace.
     *
     * @return array<string, mixed>|null
     */
    public function forId(string $contactId, bool $withValue, bool $withConsent): ?array
    {
        $contact = Contact::query()->find($contactId);

        return $contact === null ? null : $this->present($contact, $withValue, $withConsent);
    }

    /** @return array<string, mixed> */
    public function present(Contact $contact, bool $withValue, bool $withConsent): array
    {
        $conversations = $this->conversations->forContacts([$contact->id])[$contact->id] ?? [];
        $lastSeen = null;
        foreach ($conversations as $c) {
            if ($c['last_inbound_at'] !== null && ($lastSeen === null || $c['last_inbound_at'] > $lastSeen)) {
                $lastSeen = $c['last_inbound_at'];
            }
        }
        $value = $this->values->forContact($contact->id);
        $reveal = PersonalDataMask::reveals(); // #85: phone and email masked without contacts.pii.view

        return [
            'id' => $contact->id,
            'name' => $contact->name,
            'phone' => PersonalDataMask::phone($contact->phone, $reveal),
            'email' => PersonalDataMask::email($contact->email, $reveal),
            'language' => $contact->language,
            'attributes' => (object) ContactAttributes::visible($contact->customAttributes(), $this->attributes->byKey()),
            'first_seen_at' => $contact->created_at?->utc()->toIso8601String(),
            'last_seen_at' => $lastSeen,
            'updated_at' => $contact->updated_at?->utc()->toIso8601String(),
            'blocked' => $contact->blocked_at === null ? null : [
                'at' => $contact->blocked_at->utc()->toIso8601String(),
                'by' => $contact->blocked_by,
                'reason' => $contact->blocked_reason,
            ],
            'flags' => $this->flags->of($contact, $value),
            'conversations' => array_map(fn (array $c): array => [
                'id' => $c['id'], 'status' => $c['status'], 'unread_count' => $c['unread_count'], 'last_message_at' => $c['last_message_at'],
            ], $conversations),
            'value' => $withValue ? self::value($value) : null,
            'consent' => $withConsent ? $this->consent($contact->id) : null,
        ];
    }

    /**
     * The compact value for lists (#555): orders, delivery success and refusal rates (0–1 over orders that reached the
     * door, null before any), the tier.
     *
     * @return array{orders: int, delivery_success_rate: float|null, refusal_rate: float|null, tier: string}
     */
    public static function summary(CustomerValue $v): array
    {
        return ['orders' => $v->orders, 'delivery_success_rate' => $v->deliverySuccessRate(), 'refusal_rate' => $v->refusalRate(), 'tier' => self::tier($v)];
    }

    public static function tier(CustomerValue $v): string
    {
        return ValueTier::of(
            $v->delivered,
            $v->deliveredValue,
            (int) config('contacts.value.regular_orders', 2),
            (int) config('contacts.value.vip_orders', 5),
            (int) config('contacts.value.vip_value', 500_000),
        )->value;
    }

    /** @return array<string, mixed> */
    public static function value(CustomerValue $v): array
    {
        return [
            'counts' => ['orders' => $v->orders, 'open' => $v->open, 'delivered' => $v->delivered, 'returned' => $v->returned, 'refused' => $v->refused, 'cancelled' => $v->cancelled],
            'values' => ['orders' => $v->ordersValue, 'delivered' => $v->deliveredValue, 'returned' => $v->returnedValue, 'refused' => $v->refusedValue],
            'average_order_value' => $v->averageOrderValue(),
            'currency' => $v->currency,
            'first_order_at' => $v->firstOrderAt?->toIso8601String(),
            'last_order_at' => $v->lastOrderAt?->toIso8601String(),
            'delivery_success_rate' => $v->deliverySuccessRate(),
            'refusal_rate' => $v->refusalRate(),
            'tier' => self::tier($v),
        ];
    }

    /** @return array{states: list<array<string, mixed>>, may_receive: array<string, bool>} */
    private function consent(string $contactId): array
    {
        $states = $this->consents->current($contactId);
        $may = [];
        foreach (ConsentPurpose::cases() as $p) {
            $may[$p->value] = ConsentRules::mayReceive($p, $states['marketing']->status, $states['utility']->status);
        }

        return ['states' => array_values(array_map(fn (ConsentState $s): array => $s->toApi(), $states)), 'may_receive' => $may];
    }
}
