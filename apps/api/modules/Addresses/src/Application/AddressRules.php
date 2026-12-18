<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Closure;
use Illuminate\Validation\Rule;
use Modules\Addresses\Domain\Country;

/**
 * Request validation for an address, shared by every endpoint that takes one.
 *
 * `governorate` (or `region`, its country-neutral name, #296) is an Egyptian governorate code (`C`, `GZ`) or, where
 * the workspace has the `gulf` feature, a Gulf region code (`SA-01`, `AE-DU`, `KW-HA`, `QA-DA`, `BH-13`, `OM-MA`).
 * `country` is optional (the region says its own; without either, the customer's phone decides: AddressCountries); when
 * both are sent they must agree, and so must `region` and `governorate`.
 */
final class AddressRules
{
    /** @return array<string, list<mixed>> rules for an address under $prefix (e.g. 'address') */
    public static function for(string $prefix): array
    {
        return [
            $prefix => ['array'],
            "{$prefix}.raw" => ['nullable', 'string', 'max:500'],
            "{$prefix}.country" => ['nullable', 'string', Rule::enum(Country::class), self::countryAllowed()],
            "{$prefix}.governorate" => ['nullable', 'string', new RegionRule($prefix)],
            "{$prefix}.region" => ['nullable', 'string', new RegionRule($prefix)],
            "{$prefix}.area" => ['nullable', 'string', 'max:120'],
            "{$prefix}.street" => ['nullable', 'string', 'max:200'],
            "{$prefix}.building" => ['nullable', 'string', 'max:40'],
            "{$prefix}.floor" => ['nullable', 'string', 'max:20'],
            "{$prefix}.apartment" => ['nullable', 'string', 'max:20'],
            "{$prefix}.landmark" => ['nullable', 'string', 'max:200'],
        ];
    }

    /** A Gulf country only with the `gulf` feature (Egypt always). */
    public static function countryAllowed(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strtoupper($value) !== Country::Egypt->value && ! app(AddressCountries::class)->gulfEnabled()) {
                $fail('Gulf countries are not available for this workspace yet.');
            }
        };
    }
}
