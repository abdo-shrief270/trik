<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Http\CommaList;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Modules\Addresses\Application\RegionRule;
use Modules\Orders\Infrastructure\Models\Order;

/**
 * Orders by where they go, for the orders list and the confirmation board alike: `governorate` takes the codes the address
 * carries (`C`, `GZ`; `SA-01` where the Gulf is on), comma-separated, and `none`: the orders whose address names no region
 * Trik knows (a store's free text nobody has read yet). Those are in no city's list, so they need a way of their own.
 */
final class OrderRegions
{
    public const string NONE = 'none';

    /** Every Egyptian governorate and `none` fit. */
    public const int MAX = 30;

    /** @return list<string|Closure> validation rules */
    public static function rules(): array
    {
        return CommaList::rules(fn (string $code): bool => $code === self::NONE || RegionRule::countryOf($code) !== null,
            '"none" or a region code: an Egyptian governorate (GET /v1/addresses/governorates) or, where Gulf countries are on, a Gulf region (GET /v1/addresses/regions)', self::MAX);
    }

    /** Does the filter still take these codes here? A saved view keeps a Gulf region after `gulf` was turned off. */
    public static function known(mixed $value): bool
    {
        return array_all(CommaList::values($value), fn (string $code): bool => $code === self::NONE || RegionRule::countryOf($code) !== null);
    }

    /**
     * @param  Builder<Order>  $query
     * @param  mixed  $codes  a list, or one code (an export asked for before the filter took several)
     * @return Builder<Order>
     */
    public static function apply(Builder $query, mixed $codes): Builder
    {
        $codes = array_values(array_map(strval(...), array_filter((array) $codes, is_scalar(...))));
        $named = array_values(array_diff($codes, [self::NONE]));

        return $query->where(function (Builder $q) use ($codes, $named): void {
            if ($named !== []) {
                $q->whereRaw("address->>'governorate' in (".implode(', ', array_fill(0, count($named), '?')).')', $named);
            }
            if (in_array(self::NONE, $codes, true)) {
                $q->orWhereRaw("address->>'governorate' is null");
            }
        });
    }
}
