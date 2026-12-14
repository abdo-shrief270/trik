<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An organization's billing contact (#371), on the catalog.
 *
 * @property string $organization_id
 * @property string $email
 * @property string|null $company_name
 * @property string|null $tax_id
 * @property string|null $address
 * @property string|null $updated_by
 * @property Carbon|null $updated_at
 */
final class BillingContact extends Model
{
    use OnCatalog;

    public const CREATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $primaryKey = 'organization_id';

    protected $table = 'billing_contacts';

    protected $guarded = [];
}
