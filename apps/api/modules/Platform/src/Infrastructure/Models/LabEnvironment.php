<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A System Lab environment (ADR 0014): one sandbox workspace with its lab number and lab stores.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $created_by
 * @property array{number_id: string, number_secret: string, shopify_store_id: string, shopify_domain: string, easyorders_store_id: string, easyorders_store_uuid: string, easyorders_hook: string} $secrets encrypted, never serialised
 * @property array<string, mixed> $state the lab customer's phone, the last orders sent (for follow-up scenarios)
 * @property Carbon $created_at
 */
final class LabEnvironment extends Model
{
    use EncryptedAtRest;
    use HasUuids;
    use OnCatalog;

    protected $table = 'platform_lab_environments';

    protected $fillable = ['workspace_id', 'name', 'created_by', 'secrets', 'state'];

    protected $hidden = ['secrets'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['secrets' => 'encrypted:array', 'state' => 'array'];
    }

    /**
     * Its secrets. UnreadableSecret when no key can decrypt them (#362).
     *
     * @return array{number_id: string, number_secret: string, shopify_store_id: string, shopify_domain: string, easyorders_store_id: string, easyorders_store_uuid: string, easyorders_hook: string}
     */
    public function labSecrets(): array
    {
        return $this->secrets;
    }
}
