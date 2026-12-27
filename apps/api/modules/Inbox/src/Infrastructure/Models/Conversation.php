<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Inbox\Domain\ConversationStatus;
use Modules\Inbox\Domain\MessagingWindow;
use Modules\Inbox\Domain\Priority;
use Modules\Inbox\Infrastructure\Factories\ConversationFactory;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string|null $contact_id the customer (WhatsApp); null for Messenger, Instagram and website chat people
 * @property string $channel whatsapp | messenger | instagram | webchat (WP26)
 * @property string|null $identity_id the person on that channel (Channels module), for the others than WhatsApp
 * @property ConversationStatus $status
 * @property string|null $assignee_id
 * @property string|null $number_id
 * @property int $unread_count
 * @property Carbon $last_message_at
 * @property string $last_message_direction
 * @property string $last_message_type
 * @property string|null $last_message_preview
 * @property Carbon|null $last_inbound_at
 * @property Carbon|null $ad_referral_at
 * @property Carbon|null $free_until
 * @property Carbon|null $free_until_at the message whose status said it; null: Trik's own 72 hours
 * @property Carbon|null $closed_at
 * @property Priority $priority
 * @property Carbon|null $snoozed_until
 * @property string|null $snoozed_by
 * @property Carbon|null $created_at
 * @property string|null $team_id
 * @property string|null $assignment_source person|auto
 * @property Carbon|null $awaiting_since
 * @property Carbon|null $first_reply_at
 * @property Carbon|null $last_reply_at
 * @property Carbon|null $response_due_at
 * @property Carbon|null $response_breached_at
 * @property bool $last_message_automatic
 */
final class Conversation extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<ConversationFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'inbox_conversations';

    protected $guarded = ['id', 'workspace_id'];

    /** @var array<string, mixed> */
    protected $attributes = ['priority' => 'none'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'unread_count' => 'integer',
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'ad_referral_at' => 'datetime',
            'free_until' => 'datetime',
            'free_until_at' => 'datetime',
            'closed_at' => 'datetime',
            'awaiting_since' => 'datetime',
            'first_reply_at' => 'datetime',
            'last_reply_at' => 'datetime',
            'response_due_at' => 'datetime',
            'response_breached_at' => 'datetime',
            'last_message_automatic' => 'boolean',
            'priority' => Priority::class,
            'snoozed_until' => 'datetime',
        ];
    }

    /** A person still has to answer, and the target has passed (#231). */
    public function overdue(): bool
    {
        return $this->awaiting_since !== null && $this->response_due_at !== null && $this->response_due_at->isPast();
    }

    public function window(): MessagingWindow
    {
        return MessagingWindow::at(now(), $this->last_inbound_at, $this->ad_referral_at, $this->free_until);
    }

    protected static function newFactory(): ConversationFactory
    {
        return ConversationFactory::new();
    }
}
