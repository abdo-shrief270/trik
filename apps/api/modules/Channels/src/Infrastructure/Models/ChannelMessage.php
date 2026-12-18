<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Channels\Domain\Channel;

/**
 * A Messenger, Instagram or website chat message, either direction.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $account_id
 * @property string $identity_id
 * @property Channel $channel
 * @property string $direction in | out
 * @property string $type
 * @property array<string, mixed> $body
 * @property string|null $provider_message_id
 * @property string $status queued | sent | delivered | read | failed | received
 * @property array<string, mixed>|null $error
 * @property string|null $tag human_agent
 * @property string|null $sent_by
 * @property bool $automatic
 * @property Carbon|null $sent_at
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 */
final class ChannelMessage extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'channels_messages';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'body' => 'array',
            'error' => 'array',
            'automatic' => 'boolean',
            'sent_at' => 'datetime',
            'read_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * The API shape, beside WhatsApp's messages in the inbox (`channel`, no number or phone).
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        $in = $this->direction === 'in';

        return [
            'id' => $this->id,
            'channel' => $this->channel->value,
            'account_id' => $this->account_id,
            'number_id' => null,
            'direction' => $this->direction,
            'provider_message_id' => $this->provider_message_id,
            'contact_phone' => null,
            'type' => $this->type,
            'status' => $this->status,
            'error' => $this->error,
            'tag' => $this->tag,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'delivered_at' => null,
            'read_at' => $this->read_at?->toIso8601String(),
            'received_at' => $in ? $this->created_at->toIso8601String() : null,
            'created_at' => $this->created_at->toIso8601String(),
            'sent_by' => $this->sent_by,
            'automatic' => $this->automatic,
            'content' => $this->body,
            'attachment' => null,
            'quoted' => null,
        ];
    }

    public function preview(): ?string
    {
        $text = $this->body['text'] ?? null;

        return is_string($text) && $text !== '' ? mb_substr($text, 0, 195) : null;
    }
}
