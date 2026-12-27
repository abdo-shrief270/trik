<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Governorate;

/**
 * An address's region code (#296): an Egyptian governorate, or a Gulf region where the workspace has the `gulf` feature;
 * of the address's `country` when one is sent; the same as the other of `region` / `governorate` when both are sent.
 */
final class RegionRule implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly string $prefix) {}

    /** $prefix is the address's key in the request ('address'), or '' for top-level fields (a shipping rate). */
    private function key(string $field): string
    {
        return $this->prefix === '' ? $field : "{$this->prefix}.{$field}";
    }

    /** @param array<string, mixed> $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        $country = self::countryOf($value);
        if ($country === null) {
            $fail('Not a known region: an Egyptian governorate (GET /v1/addresses/governorates) or, where Gulf countries are on, a Gulf region (GET /v1/addresses/regions).');

            return;
        }
        $sent = Arr::get($this->data, $this->key('country'));
        if (is_string($sent) && $sent !== '' && $country->value !== strtoupper($sent)) {
            $fail('This region is not in the address\'s country.');
        }
        foreach (['region', 'governorate'] as $other) {
            $twin = Arr::get($this->data, $this->key($other));
            if (is_string($twin) && $twin !== '' && $twin !== $value) {
                $fail('`region` and `governorate` name different regions: send one.');
            }
        }
    }

    /** The country of a region this workspace knows (a Gulf one only where `gulf` is on), or null. */
    public static function countryOf(string $code): ?Country
    {
        return match (true) {
            Governorate::tryFrom($code) !== null => Country::Egypt,
            app(GulfPlaces::class)->region($code) !== null && app(AddressCountries::class)->gulfEnabled() => Country::ofRegion($code),
            default => null,
        };
    }
}
