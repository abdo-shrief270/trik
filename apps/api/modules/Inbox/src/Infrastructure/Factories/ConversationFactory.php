<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Domain\ConversationStatus;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Platform\Application\Demo\EgyptianFake;

/**
 * An open conversation with a made-up Egyptian customer who just wrote (#93). Create inside a workspace. The row only:
 * no messages (deliver webhooks through the WhatsApp module for those).
 *
 * @extends Factory<Conversation>
 */
final class ConversationFactory extends Factory
{
    protected $model = Conversation::class;

    private const array OPENERS = ['السلام عليكم، الأوردر هيوصل امتى؟', 'ممكن أعرف سعر الفستان الأسود مقاس M؟', 'عايزة أغير العنوان لو سمحت', 'تمام، أكدت الطلب', 'هو الشحن لإسكندرية بكام؟', 'Hi, is the power bank still available?'];

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $at = now()->subMinutes(random_int(1, 60 * 24));

        return [
            // a new customer's contact, through the Contacts module (as an inbound message creates it)
            'contact_id' => function (): string {
                $phone = EgyptianFake::mobile();

                return app(ContactDirectory::class)->resolve([$phone => EgyptianFake::name()])[$phone];
            },
            'status' => ConversationStatus::Open,
            'unread_count' => random_int(1, 4),
            'last_message_at' => $at,
            'last_inbound_at' => $at,
            'awaiting_since' => $at,
            'last_message_direction' => 'in',
            'last_message_type' => 'text',
            'last_message_preview' => self::OPENERS[array_rand(self::OPENERS)],
        ];
    }

    public function closed(): self
    {
        return $this->state(fn (): array => ['status' => ConversationStatus::Closed, 'closed_at' => now(), 'unread_count' => 0, 'awaiting_since' => null]);
    }
}
