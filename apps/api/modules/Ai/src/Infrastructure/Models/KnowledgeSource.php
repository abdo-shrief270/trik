<?php

declare(strict_types=1);

namespace Modules\Ai\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something the agent may answer from (#256): a page of the seller's site, an uploaded document, an FAQ entry or an
 * approved answer from the review queue (#264).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $kind url, document, faq, answer
 * @property string $title
 * @property string|null $url
 * @property string|null $media_id
 * @property string|null $question
 * @property string|null $answer
 * @property string $status pending, ready, failed
 * @property string|null $error
 * @property int $chunk_count
 * @property string|null $content_hash
 * @property string|null $answer_id
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $refreshed_at
 */
final class KnowledgeSource extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'ai_knowledge_sources';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['chunk_count' => 'integer', 'refreshed_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'title' => $this->title, 'url' => $this->url, 'media_id' => $this->media_id,
            'question' => $this->question, 'answer' => $this->answer, 'status' => $this->status, 'error' => $this->error,
            'chunk_count' => $this->chunk_count, 'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(), 'refreshed_at' => $this->refreshed_at?->toIso8601String(),
        ];
    }
}
