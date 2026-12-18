<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaStatus;
use Modules\WhatsApp\Application\MessageHistory;

/**
 * Customers' voice notes as text (#232, #258): transcribed once per message (stored in ai_transcripts), shown under the
 * audio and read by the agent. Only a clean (scanned) audio file is sent to the model. A file still downloading or being
 * scanned answers 409 `media-not-ready` (the agent waits and retries).
 */
final class Transcripts
{
    public function __construct(
        private readonly MessageHistory $messages,
        private readonly MediaLibrary $media,
        private readonly AiClient $ai,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array{message_id: string, status: string, language: string|null, text: string|null, created_at: string|null}|null */
    public function find(string $messageId): ?array
    {
        $row = DB::table('ai_transcripts')->where('message_id', $messageId)->first();

        return $row === null ? null : self::shape($row);
    }

    /** @return array{message_id: string, status: string, language: string|null, text: string|null, created_at: string|null} */
    public function transcribe(string $messageId): array
    {
        $existing = $this->find($messageId);
        if ($existing !== null && $existing['status'] === 'done') {
            return $existing;
        }
        $message = $this->messages->inboundMedia($messageId) ?? throw Problem::notFound();
        if ($message['type'] !== 'audio') {
            throw Problem::unprocessable('not-a-voice-note', 'Only voice notes and audio messages can be transcribed.');
        }
        $file = $message['media_id'] === null ? null : $this->media->find($message['media_id']);
        if ($file === null || $file->status !== MediaStatus::Clean) {
            throw Problem::conflict('media-not-ready', 'The voice note is still downloading or being scanned. Try again shortly.');
        }

        $local = (string) tempnam(sys_get_temp_dir(), 'trik-ai-voice-');
        try {
            $in = $this->media->readStream($file->id);
            $out = fopen($local, 'wb');
            if ($out === false) {
                throw new \RuntimeException('Temporary file not writable.');
            }
            stream_copy_to_stream($in, $out, 25 * 1024 * 1024);
            fclose($in);
            fclose($out);
            [$t] = $this->ai->transcribe($local, $file->mime);
        } finally {
            @unlink($local);
        }

        DB::statement(<<<'SQL'
            insert into ai_transcripts (message_id, workspace_id, media_id, contact_phone, status, language, text, seconds, created_at)
            values (?, ?, ?, ?, 'done', ?, ?, ?, now())
            on conflict (message_id) do update set status = 'done', language = excluded.language, text = excluded.text, seconds = excluded.seconds, error = null
            SQL, [$messageId, $this->tenant->require(), $file->id, $message['contact_phone'], $t->language === null ? null : mb_substr($t->language, 0, 8), mb_substr($t->text, 0, 20000), $t->seconds]);

        return $this->find($messageId) ?? throw Problem::notFound();
    }

    /** @return array{message_id: string, status: string, language: string|null, text: string|null, created_at: string|null} */
    private static function shape(\stdClass $row): array
    {
        return [
            'message_id' => (string) $row->message_id, 'status' => (string) $row->status, 'language' => $row->language === null ? null : (string) $row->language,
            'text' => $row->text === null ? null : (string) $row->text, 'created_at' => $row->created_at === null ? null : Carbon::parse((string) $row->created_at)->utc()->toIso8601String(),
        ];
    }
}
