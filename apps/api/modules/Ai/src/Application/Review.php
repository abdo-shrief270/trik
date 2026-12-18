<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Ai\Infrastructure\Models\Answer;
use Modules\Workspaces\Application\AuditLog;

/**
 * The human review queue (#264): a reviewer rates the agent's replies, approves them, corrects them or rejects them.
 * An approved or corrected reply can join the agent's knowledge (kind `answer`), so the next customer asking the same
 * thing gets the reviewed answer.
 */
final class Review
{
    public function __construct(private readonly Knowledge $knowledge, private readonly AuditLog $audit) {}

    /**
     * @param  array{status: string, rating?: int|null, corrected_text?: string|null, add_to_knowledge?: bool}  $data
     */
    public function review(Answer $answer, array $data, string $reviewerId, string $workspaceId): Answer
    {
        if ($answer->outcome !== 'replied' && $answer->reply === null) {
            throw Problem::conflict('nothing-to-review', 'The agent did not write a reply for this message.');
        }
        $status = $data['status'];
        $corrected = isset($data['corrected_text']) ? trim((string) $data['corrected_text']) : null;
        if ($status === 'corrected' && ($corrected === null || $corrected === '')) {
            throw Problem::invalid(['corrected_text' => ['Write the corrected reply.']]);
        }

        return DB::transaction(function () use ($answer, $data, $status, $corrected, $reviewerId, $workspaceId): Answer {
            $answer->fill([
                'review_status' => $status, 'rating' => $data['rating'] ?? ($status === 'rejected' ? -1 : ($status === 'approved' ? 1 : $answer->rating)),
                'corrected_text' => $status === 'corrected' ? $corrected : null, 'reviewed_by' => $reviewerId, 'reviewed_at' => now(),
            ])->save();
            $learned = false;
            if (($data['add_to_knowledge'] ?? false) && in_array($status, ['approved', 'corrected'], true) && $answer->customer_text !== null) {
                $this->knowledge->addApprovedAnswer($answer->customer_text, $corrected ?? (string) $answer->reply, $answer->id, $reviewerId);
                $learned = true;
            }
            $this->audit->workspace($workspaceId, 'ai.answer_reviewed', $reviewerId, null, ['answer_id' => $answer->id, 'status' => $status, 'added_to_knowledge' => $learned]);

            return $answer;
        });
    }
}
