<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Contacts\Infrastructure\Factories\ContactFactory;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $phone
 * @property string|null $name
 * @property string|null $email
 * @property string|null $language
 * @property Carbon|null $blocked_at
 * @property string|null $blocked_by
 * @property string|null $blocked_reason
 * @property Carbon|null $flagged_at
 * @property string|null $flagged_by
 * @property string|null $flag_reason
 * @property string|null $merged_into_id
 * @property Carbon|null $merged_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * The `attributes` column (custom attributes, #73) shares its name with Eloquent's own property: read it with
 * customAttributes(), write it with setAttribute('attributes', …) or fill().
 *
 * A contact merged into another (#273) keeps its row (its consent ledger and timeline are append-only) but is left out
 * of every query through the `unmerged` global scope; `Contact::withMerged()` reads it (phone lookups, privacy, undo).
 */
final class Contact extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<ContactFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'contacts_contacts';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['attributes' => 'array', 'blocked_at' => 'datetime', 'flagged_at' => 'datetime', 'merged_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::addGlobalScope('unmerged', function (Builder $query): void {
            $query->whereNull('contacts_contacts.merged_into_id');
        });
    }

    /** @return Builder<self> every contact, merged ones included */
    public static function withMerged(): Builder
    {
        return self::query()->withoutGlobalScope('unmerged');
    }

    /** @return array<string, string|int|float> */
    public function customAttributes(): array
    {
        $value = $this->getAttribute('attributes');

        /** @var array<string, string|int|float> */
        return is_array($value) ? $value : [];
    }

    protected static function newFactory(): ContactFactory
    {
        return ContactFactory::new();
    }
}
