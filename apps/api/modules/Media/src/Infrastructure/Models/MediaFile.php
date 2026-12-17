<?php

declare(strict_types=1);

namespace Modules\Media\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Domain\MediaStatus;

/**
 * @property string $id
 * @property string $workspace_id
 * @property MediaKind $kind
 * @property string $purpose message | deposit_proof
 * @property string $source upload | inbound
 * @property MediaStatus $status
 * @property string $disk
 * @property string $path
 * @property string $mime
 * @property int $size
 * @property string $sha256
 * @property string $filename
 * @property string|null $uploaded_by
 * @property string|null $message_id
 * @property Carbon|null $attached_at
 * @property string|null $scanner
 * @property Carbon|null $scanned_at
 * @property string|null $scan_signature
 * @property string|null $converted_from
 * @property array<string, array{id: string, at: string}> $provider_ids number id => the provider's media id and when it was uploaded
 * @property Carbon|null $expires_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 */
final class MediaFile extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'media_files';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => MediaKind::class,
            'status' => MediaStatus::class,
            'size' => 'integer',
            'provider_ids' => 'array',
            'attached_at' => 'datetime',
            'scanned_at' => 'datetime',
            'expires_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
