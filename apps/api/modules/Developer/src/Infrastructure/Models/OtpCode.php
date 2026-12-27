<?php

declare(strict_types=1);

namespace Modules\Developer\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A one-time code sent through the API (#287). Never the code: its HMAC.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $key_id
 * @property string $phone
 * @property string $code_hash
 * @property string $channel whatsapp | sms
 * @property string $language ar | en (the SMS text)
 * @property bool $sms_fallback
 * @property bool $sandbox
 * @property string $status pending | verified | expired | failed
 * @property int $attempts
 * @property int $max_attempts
 * @property string|null $message_id
 * @property Carbon $expires_at
 * @property Carbon|null $fell_back_at
 * @property Carbon|null $verified_at
 * @property Carbon|null $sms_claimed_at handed to the SMS gateway (never a second time)
 * @property Carbon $created_at
 */
final class OtpCode extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'developer_otp_codes';

    protected $fillable = ['id', 'key_id', 'phone', 'code_hash', 'channel', 'language', 'sms_fallback', 'sandbox', 'status', 'attempts', 'max_attempts', 'message_id', 'expires_at', 'fell_back_at', 'verified_at'];

    protected $hidden = ['code_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sms_fallback' => 'boolean', 'sandbox' => 'boolean', 'attempts' => 'integer', 'max_attempts' => 'integer', 'expires_at' => 'datetime', 'fell_back_at' => 'datetime', 'verified_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
