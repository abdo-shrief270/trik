<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One entry of the consent ledger (append-only: written by ContactConsents in SQL, read here for the history).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $channel
 * @property string $purpose
 * @property string $status
 * @property string $source
 * @property bool $attested
 * @property string|null $actor_id
 * @property Carbon|null $created_at
 */
final class Consent extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'contacts_consents';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['attested' => 'boolean', 'created_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'channel' => $this->channel,
            'purpose' => $this->purpose,
            'status' => $this->status,
            'source' => $this->source,
            'attested' => $this->attested,
            'actor_id' => $this->actor_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
