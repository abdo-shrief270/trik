<?php

declare(strict_types=1);

namespace Modules\Team\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A branch (#291): the governorates and districts it serves, and the team that answers its customers.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $team_id
 * @property string $regions a Postgres array literal; use Branch::list()
 * @property string $districts a Postgres array literal; use Branch::list()
 * @property bool $fallback
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Branch extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'team_branches';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['fallback' => 'boolean'];
    }

    /** @return list<string> a text[] column's values (codes never hold commas, quotes or braces) */
    public static function list(mixed $literal): array
    {
        $inner = trim((string) $literal, '{}');

        return $inner === '' ? [] : array_values(array_map(fn (string $v): string => trim($v, '"'), explode(',', $inner)));
    }

    /** @param list<string> $values */
    public static function literal(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }
}
