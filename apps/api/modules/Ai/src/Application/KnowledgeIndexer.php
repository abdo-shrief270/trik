<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Http\ResponseLimit;
use App\Support\Http\ResponseTooLarge;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Ai\Domain\Chunker;
use Modules\Ai\Domain\HtmlText;
use Modules\Ai\Infrastructure\Models\KnowledgeSource;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaStatus;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * Turns a source into chunks with embeddings (#256). A page is fetched through SafeUrl (https, public addresses only,
 * each redirect checked, at most AI_KNOWLEDGE_MAX_BYTES read); a document is read from Media (clean files only). The
 * same content again only touches `refreshed_at`. A failure marks the source `failed` with a stable code
 * (unsafe-url, fetch-failed, too-large, not-text, empty, media-not-ready, knowledge-full) and keeps its old chunks.
 */
final class KnowledgeIndexer
{
    public function __construct(
        private readonly SafeUrl $safe,
        private readonly MediaLibrary $media,
        private readonly AiClient $ai,
        private readonly TenantContext $tenant,
        private readonly SandboxWorkspaces $sandbox,
    ) {}

    public function index(string $sourceId): void
    {
        $source = KnowledgeSource::query()->find($sourceId);
        if ($source === null) {
            return; // removed meanwhile
        }
        try {
            $text = $this->text($source);
        } catch (IndexFailure $e) {
            $source->fill(['status' => 'failed', 'error' => $e->getMessage()])->save();
            Log::info('ai.knowledge_failed', ['source_id' => $source->id, 'code' => $e->getMessage()]);

            return;
        }

        $hash = hash('sha256', $text);
        if ($source->status === 'ready' && $source->content_hash === $hash) {
            $source->fill(['refreshed_at' => now()])->save();

            return;
        }
        $chunks = $source->kind === 'url' || $source->kind === 'document' ? Chunker::split($text) : [$text];
        $others = DB::table('ai_knowledge_chunks')->where('source_id', '!=', $source->id)->count(); // early; again under the lock
        if ($chunks === [] || $others + count($chunks) > (int) config('ai.knowledge.max_chunks', 3000)) {
            $source->fill(['status' => 'failed', 'error' => $chunks === [] ? 'empty' : 'knowledge-full'])->save();

            return;
        }

        $rows = [];
        foreach (array_chunk($chunks, 64) as $batch) {
            $embeddings = $this->ai->embed($batch);
            foreach ($batch as $i => $content) {
                $rows[] = [
                    'id' => (string) Str::uuid7(), 'workspace_id' => $this->tenant->require(), 'source_id' => $source->id,
                    'position' => count($rows), 'content' => $content, 'embedding_model' => $embeddings->model,
                    'embedding' => '{'.implode(',', array_map(fn (float $x): string => (string) $x, $embeddings->vectors[$i])).'}',
                    'created_at' => now(),
                ];
            }
        }
        $max = (int) config('ai.knowledge.max_chunks', 3000);
        $written = DB::transaction(function () use ($source, $rows, $hash, $max): bool {
            // the cap counted again under the workspace's knowledge lock: another source indexed while this one was
            // embedded can't take the workspace past it
            Knowledge::lockSize($this->tenant->require());
            if (DB::table('ai_knowledge_chunks')->where('source_id', '!=', $source->id)->count() + count($rows) > $max) {
                $source->fill(['status' => 'failed', 'error' => 'knowledge-full'])->save();

                return false;
            }
            DB::table('ai_knowledge_chunks')->where('source_id', $source->id)->delete();
            foreach (array_chunk($rows, 200) as $part) {
                DB::table('ai_knowledge_chunks')->insert($part);
            }
            $source->fill(['status' => 'ready', 'error' => null, 'chunk_count' => count($rows), 'content_hash' => $hash, 'refreshed_at' => now()])->save();

            return true;
        });
        if (! $written) {
            return;
        }
        Log::info('ai.knowledge_indexed', ['source_id' => $source->id, 'chunks' => count($rows)]);
    }

    /** @throws IndexFailure */
    private function text(KnowledgeSource $source): string
    {
        $max = (int) config('ai.knowledge.max_bytes', 2_000_000);
        $text = match ($source->kind) {
            'url' => $this->fetch((string) $source->url, $max),
            'document' => $this->read((string) $source->media_id, $max),
            default => "Q: {$source->question}\nA: {$source->answer}",
        };
        $text = trim((string) preg_replace('/[^\P{C}\n\t]/u', '', mb_convert_encoding($text, 'UTF-8', 'UTF-8')));
        if ($text === '') {
            throw new IndexFailure('empty');
        }

        return $text;
    }

    /** @throws IndexFailure */
    private function fetch(string $url, int $max): string
    {
        if ($this->sandbox->is($this->tenant->require())) {
            throw new IndexFailure('lab-no-fetch'); // ADR 0014: a lab workspace never calls outside services
        }
        $limit = new ResponseLimit($max);
        try {
            $response = $limit->send(Http::timeout(15)->withUserAgent('TrikBot/1.0 (+https://trik.chat)'),
                fn ($http) => $this->safe->send($http, 'GET', $url, [], 3));
        } catch (UnsafeUrl) {
            throw new IndexFailure('unsafe-url');
        } catch (ResponseTooLarge) {
            throw new IndexFailure('too-large');
        } catch (HttpClientException) {
            throw new IndexFailure('fetch-failed');
        }
        if (! $response->successful()) {
            throw new IndexFailure('fetch-failed');
        }
        $type = strtolower((string) $response->header('Content-Type'));
        if (str_contains($type, 'text/html') || str_contains($type, 'application/xhtml')) {
            return HtmlText::of($response->body());
        }
        if (str_starts_with($type, 'text/plain') || str_starts_with($type, 'text/markdown') || str_starts_with($type, 'text/csv')) {
            return $response->body();
        }

        throw new IndexFailure('not-text');
    }

    /** @throws IndexFailure */
    private function read(string $mediaId, int $max): string
    {
        $file = $this->media->find($mediaId);
        if ($file === null || $file->status !== MediaStatus::Clean) {
            throw new IndexFailure('media-not-ready');
        }
        if ($file->size > $max) {
            throw new IndexFailure('too-large');
        }
        $stream = $this->media->readStream($mediaId);
        try {
            return (string) stream_get_contents($stream, $max);
        } finally {
            fclose($stream);
        }
    }
}
