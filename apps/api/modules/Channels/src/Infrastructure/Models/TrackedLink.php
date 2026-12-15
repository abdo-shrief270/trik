<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A campaign's link that becomes one personal short link per recipient (#128).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $campaign_id
 * @property string $code
 * @property string $url
 * @property string $place button | body
 * @property int $position
 * @property string $secret the recipients' token key, hex (use secret())
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TrackedLink extends Model
{
    use BelongsToWorkspace;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'channels_tracked_links';

    protected $guarded = ['workspace_id'];

    protected $hidden = ['secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** The 16-byte key of the recipients' tokens. */
    public function secret(): string
    {
        return (string) hex2bin($this->secret);
    }
}
