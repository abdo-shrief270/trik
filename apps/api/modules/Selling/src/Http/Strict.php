<?php

declare(strict_types=1);

namespace Modules\Selling\Http;

use App\Support\Http\Problem;
use Illuminate\Http\Request;

/** Validation that also refuses fields an endpoint doesn't take (a forged `workspace_id`, `status`, `used_count`…). */
final class Strict
{
    /**
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     */
    public static function validate(Request $request, array $rules): array
    {
        $top = array_values(array_unique(array_map(fn (string $k): string => explode('.', $k)[0], array_keys($rules))));
        $unknown = array_values(array_diff(array_keys($request->all()), $top));
        if ($unknown !== []) {
            throw Problem::invalid(array_fill_keys($unknown, ['This field is not accepted.']));
        }

        return $request->validate($rules);
    }

    public static function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
