<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A courier's settlement report, imported once (#202): the cash it collected and its fees, matched to shipments.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $account_id
 * @property string $provider
 * @property string $reference
 * @property string $source api | csv
 * @property Carbon|null $settled_on
 * @property int $lines
 * @property int $matched
 * @property int $cod_collected
 * @property int $fees
 * @property string $currency
 * @property list<string> $unmatched tracking numbers no shipment matched (the first 100)
 * @property string|null $imported_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Settlement extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'couriers_settlements';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['settled_on' => 'date', 'unmatched' => 'array', 'lines' => 'integer', 'matched' => 'integer', 'cod_collected' => 'integer', 'fees' => 'integer'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'provider' => $this->provider,
            'reference' => $this->reference,
            'source' => $this->source,
            'settled_on' => $this->settled_on?->toDateString(),
            'lines' => $this->lines,
            'matched' => $this->matched,
            'unmatched' => $this->unmatched,
            'cod_collected' => $this->cod_collected,
            'fees' => $this->fees,
            'net' => $this->cod_collected - $this->fees,
            'currency' => $this->currency,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
