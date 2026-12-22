<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Http\Problem;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Ai\Application\Jobs\IngestSource;
use Modules\Ai\Infrastructure\Models\KnowledgeSource;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaStatus;

/**
 * What the agent may answer from (#256). Sources are added by the seller (a page of their site, a text document they
 * uploaded through Media, an FAQ entry) or by a reviewer who approves or corrects an answer (#264). Each is indexed by
 * IngestSource after the commit: fetched or read, chunked, embedded. The catalogue is not copied here: the agent reads
 * products and prices live (AgentTools), so a price is never stale.
 */
final class Knowledge
{
    /** Document types read as text. PDF and Office files need a text extractor Trik doesn't ship yet. */
    public const array DOCUMENT_TYPES = ['text/plain', 'text/csv', 'text/markdown'];

    public function __construct(private readonly SafeUrl $safe, private readonly MediaLibrary $media, private readonly AiAudit $audit, private readonly TenantContext $tenant) {}

    /**
     * Serialises changes to the workspace's knowledge size (#585 follow-up): the source and chunk caps are counted under
     * this transaction-scoped lock, so two concurrent adds (or two indexing jobs) can't both pass a cap by counting
     * before either has written. Call it inside the transaction that writes.
     */
    public static function lockSize(string $workspaceId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['ai:knowledge:'.$workspaceId]);
    }

    private function full(): Problem
    {
        return Problem::conflict('knowledge-full', 'The agent\'s knowledge has as many sources as it can hold. Remove one first.');
    }

    /**
     * @param  array{kind: string, title?: string|null, url?: string|null, media_id?: string|null, question?: string|null, answer?: string|null}  $data
     */
    public function add(array $data, ?string $userId): KnowledgeSource
    {
        $max = (int) config('ai.knowledge.max_sources', 200);
        if (KnowledgeSource::query()->count() >= $max) {
            throw $this->full(); // early, before any URL or file check; counted again under the lock below
        }
        $attributes = ['kind' => $data['kind'], 'status' => 'pending', 'created_by' => $userId];
        switch ($data['kind']) {
            case 'url':
                $url = trim((string) ($data['url'] ?? ''));
                try {
                    $this->safe->check($url);
                } catch (UnsafeUrl $e) {
                    throw Problem::invalid(['url' => [$e->getMessage()]]);
                }
                $attributes += ['url' => $url, 'title' => $data['title'] ?? mb_substr((string) parse_url($url, PHP_URL_HOST).(string) parse_url($url, PHP_URL_PATH), 0, 255)];
                break;
            case 'document':
                $file = $this->media->find((string) ($data['media_id'] ?? ''));
                if ($file === null) {
                    throw Problem::invalid(['media_id' => ['No such file in this workspace.']]);
                }
                if ($file->status !== MediaStatus::Clean) {
                    throw Problem::conflict('media-not-ready', 'The file has not passed its virus scan yet.');
                }
                if (! in_array($file->mime, self::DOCUMENT_TYPES, true)) {
                    throw Problem::unprocessable('document-type-not-supported', 'Upload the document as plain text or CSV.');
                }
                $attributes += ['media_id' => $file->id, 'title' => $data['title'] ?? $file->filename];
                break;
            default: // faq
                $question = trim((string) ($data['question'] ?? ''));
                $attributes += ['question' => $question, 'answer' => trim((string) ($data['answer'] ?? '')), 'title' => $data['title'] ?? mb_substr($question, 0, 255)];
        }

        $source = DB::transaction(function () use ($attributes, $userId, $max): KnowledgeSource {
            self::lockSize($this->tenant->require());
            if (KnowledgeSource::query()->count() >= $max) {
                throw $this->full();
            }
            $source = KnowledgeSource::query()->create($attributes);
            $this->audit->record('person', 'knowledge.add', 'ok', null, ['kind' => $source->kind, 'source_id' => $source->id], [], null, null, $userId);

            return $source;
        });
        IngestSource::dispatch($source->id)->afterCommit();

        return $source;
    }

    /** An approved or corrected answer becomes an FAQ-like source (#264): reviewed answers improve later ones. */
    public function addApprovedAnswer(string $question, string $answer, string $answerId, ?string $userId): KnowledgeSource
    {
        $existing = KnowledgeSource::query()->where('answer_id', $answerId)->first();
        if ($existing !== null) {
            $existing->fill(['question' => $question, 'answer' => $answer, 'status' => 'pending'])->save();
            IngestSource::dispatch($existing->id)->afterCommit();

            return $existing;
        }
        $source = KnowledgeSource::query()->create([
            'kind' => 'answer', 'status' => 'pending', 'created_by' => $userId, 'answer_id' => $answerId,
            'question' => mb_substr($question, 0, 4000), 'answer' => mb_substr($answer, 0, 4000), 'title' => mb_substr($question, 0, 255),
        ]);
        IngestSource::dispatch($source->id)->afterCommit();

        return $source;
    }

    public function refresh(KnowledgeSource $source, ?string $userId): KnowledgeSource
    {
        $source->fill(['status' => 'pending', 'error' => null])->save();
        $this->audit->record('person', 'knowledge.refresh', 'ok', null, ['source_id' => $source->id], [], null, null, $userId);
        IngestSource::dispatch($source->id)->afterCommit();

        return $source;
    }

    public function remove(KnowledgeSource $source, ?string $userId): void
    {
        DB::transaction(function () use ($source, $userId): void {
            $source->delete(); // its chunks go with it (foreign key)
            $this->audit->record('person', 'knowledge.remove', 'ok', null, ['source_id' => $source->id, 'kind' => $source->kind], [], null, null, $userId);
        });
    }
}
