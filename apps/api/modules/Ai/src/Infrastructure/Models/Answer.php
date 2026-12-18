<?php

declare(strict_types=1);

namespace Modules\Ai\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One turn of the agent for one customer message, and its review (#264).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $contact_phone
 * @property string $inbound_message_id
 * @property string|null $message_id
 * @property string|null $customer_text
 * @property string|null $reply
 * @property string|null $language
 * @property string|null $dialect
 * @property list<array<string, mixed>> $sources
 * @property list<array<string, mixed>> $tools
 * @property string $outcome pending, replied, handed_off, skipped, failed
 * @property string|null $reason
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cost_micros
 * @property int|null $rating
 * @property string $review_status pending, approved, corrected, rejected
 * @property string|null $corrected_text
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $created_at
 */
final class Answer extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'ai_answers';

    protected $guarded = ['workspace_id'];

    protected $attributes = ['sources' => '[]', 'tools' => '[]', 'outcome' => 'pending', 'review_status' => 'pending', 'input_tokens' => 0, 'output_tokens' => 0, 'cost_micros' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sources' => 'array', 'tools' => 'array', 'input_tokens' => 'integer', 'output_tokens' => 'integer', 'cost_micros' => 'integer',
            'rating' => 'integer', 'reviewed_at' => 'datetime',
        ];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id, 'conversation_id' => $this->conversation_id, 'inbound_message_id' => $this->inbound_message_id,
            'message_id' => $this->message_id, 'customer_text' => $this->customer_text, 'reply' => $this->reply,
            'language' => $this->language, 'dialect' => $this->dialect, 'sources' => $this->sources, 'tools' => $this->tools,
            'outcome' => $this->outcome, 'reason' => $this->reason, 'cost_micros' => $this->cost_micros, 'rating' => $this->rating,
            'review_status' => $this->review_status, 'corrected_text' => $this->corrected_text, 'reviewed_by' => $this->reviewed_by,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
