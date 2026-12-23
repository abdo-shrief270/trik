<?php

declare(strict_types=1);

namespace Modules\Media\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Modules\Media\Domain\MediaStatus;
use Modules\Media\Infrastructure\Models\MediaFile;

/**
 * The files customers sent on WhatsApp, in privacy requests (#293, #94 review). The export lists them (what, how big,
 * when, still kept or not; never the bytes). A store's redaction request leaves them, like the conversation they belong
 * to (WhatsApp's source does the same); a direct erasure (`erase`) erases them: the bytes are deleted and the row keeps
 * nothing that names the person (MediaLibrary::erase). Deposit proofs go with their deposit (Payments) and couriers'
 * return photos with Couriers.
 *
 * A customer's files are found through their messages (`media_files.message_id` → `whatsapp_messages.contact_phone`,
 * read by id only: the messages table is WhatsApp's, not its model). WhatsApp's own erasure deletes those messages, so
 * this source must run before it: sources run in the order their modules register (alphabetical, Media before WhatsApp),
 * which MediaPersonalDataTest checks.
 */
final class MediaPersonalData implements PersonalDataSource
{
    public const int EXPORT_LIMIT = 5000;

    public function __construct(private readonly TenantContext $tenant) {}

    public function name(): string
    {
        return 'media';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        if ($subject->phones === []) {
            return [];
        }

        return array_values($this->files($subject->phones, self::EXPORT_LIMIT)->map(fn (MediaFile $f): array => [
            'id' => $f->id, 'kind' => $f->kind->value, 'mime_type' => $f->mime, 'size' => $f->size, 'filename' => $f->filename,
            'kept' => $f->status !== MediaStatus::Deleted, 'received_at' => $f->created_at?->toIso8601String(),
        ])->all());
    }

    public function redact(DataSubject $subject): int
    {
        if (! $subject->erase || $subject->phones === []) {
            return 0;
        }
        $erased = 0;
        do {
            $ids = array_values(array_map('strval', $this->files($subject->phones, 1000, liveOnly: true)->modelKeys()));
            $erased += $count = app(MediaLibrary::class)->erase($ids);
        } while ($count > 0 && count($ids) === 1000);

        return $erased;
    }

    /**
     * Files customers with these phones sent (inbound, attached to their messages), oldest first.
     *
     * @param  list<string>  $phones
     * @return Collection<int, MediaFile>
     */
    private function files(array $phones, int $limit, bool $liveOnly = false): Collection
    {
        $workspace = $this->tenant->require();

        return MediaFile::query()
            ->where('source', 'inbound')->where('purpose', MediaLibrary::PURPOSE_MESSAGE)
            ->when($liveOnly, fn ($q) => $q->where('status', '!=', MediaStatus::Deleted->value))
            // the (workspace_id, contact_phone, created_at) index on the messages, then media_files_message_idx
            ->whereIn('message_id', fn (Builder $q) => $q->select('id')->from('whatsapp_messages')->where('workspace_id', $workspace)->whereIn('contact_phone', $phones))
            ->orderBy('created_at')->orderBy('id')->limit($limit)
            ->get();
    }
}
