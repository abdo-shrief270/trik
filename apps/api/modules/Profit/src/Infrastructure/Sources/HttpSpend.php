<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Sources;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Profit\Application\Contracts\AdSpendFailed;
use Modules\Profit\Domain\Currency;

/** Shared HTTP handling of the live sources: timeouts, error mapping (never the body or token in a message), amounts. */
final class HttpSpend
{
    public const int MAX_PAGES = 50;

    public static function client(): PendingRequest
    {
        return Http::timeout(30)->connectTimeout(10)->acceptJson()->withUserAgent('Trik/1.0');
    }

    /** @param \Closure(): Response $call */
    public static function send(\Closure $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new AdSpendFailed('unavailable', true);
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new AdSpendFailed('token-invalid');
        }
        if ($response->status() === 429) {
            throw new AdSpendFailed('rate-limited', true);
        }
        if ($response->serverError()) {
            throw new AdSpendFailed('unavailable', true);
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new AdSpendFailed('bad-response');
        }

        return $response;
    }

    /** A decimal amount in major units ("12.34", 12.3) as minor units of the currency. */
    public static function major(mixed $value, string $currency): int
    {
        if (! is_numeric($value)) {
            return 0;
        }

        return max(0, (int) round((float) $value * 10 ** Currency::digits($currency), 0, PHP_ROUND_HALF_UP));
    }

    /** An amount in micros of the currency (Google, Snapchat) as minor units. */
    public static function micros(mixed $value, string $currency): int
    {
        if (! is_numeric($value)) {
            return 0;
        }

        return max(0, (int) round((float) $value / 10 ** (6 - Currency::digits($currency)), 0, PHP_ROUND_HALF_UP));
    }

    public static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 255) : null;
    }

    public static function id(mixed $value): string
    {
        return is_scalar($value) ? mb_substr(trim((string) $value), 0, 100) : '';
    }

    public static function count(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
