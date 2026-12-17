<?php

declare(strict_types=1);

namespace App\Support\Developer;

use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Input rules every public API controller shares (#284): unknown top-level fields are refused (422 `unknown-fields`:
 * a forged `workspace_id` or `status` never slips through), the caller is the developer key (never a member), and
 * `updated_since` filters parse one way everywhere.
 */
final class PublicInput
{
    public static function caller(Request $request): ApiCaller
    {
        return ApiCaller::of($request) ?? throw Problem::make(401, 'invalid-api-key', 'Send a valid API key.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $allowed  top-level fields; anything else is refused
     * @return array<string, mixed>
     */
    public static function validate(array $input, array $rules, array $allowed): array
    {
        $unknown = array_values(array_diff(array_keys($input), $allowed));
        if ($unknown !== []) {
            throw Problem::unprocessable('unknown-fields', 'Unknown fields: '.implode(', ', $unknown).'.', ['fields' => $unknown]);
        }

        return Validator::make($input, $rules)->validate();
    }

    /**
     * Query filters: only the listed ones (and the pagination parameters) are accepted.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function query(Request $request, array $rules): array
    {
        return self::validate($request->query(), [...$rules, 'per_page' => ['sometimes'], 'cursor' => ['sometimes']], [...array_keys($rules), 'per_page', 'cursor']);
    }

    /** `updated_since` as UTC, or null. */
    public static function since(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->utc() : null;
    }

    /** @return list<string> */
    public static function sinceRule(): array
    {
        return ['sometimes', 'date'];
    }
}
