<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * `customer-link:<name>,<wrong>[,<per link>]`: the limits of a link that a shop's customers open without signing in.
 *
 * Thousands of phones of one mobile network share an address, and an open page reads again every 15 seconds: counting all of an address's
 * reads together (`throttle:60,1`) turned the sixteenth customer away. So an address may read a lot (the route's own `throttle:`), and what
 * is scarce is counted for itself:
 *  - **wrong links** (a 404): at most `<wrong>` a minute per address. Above it, a link this address hasn't opened is refused before it is
 *    looked up, whether it is right or not, so a guess learns nothing. A page that is open there goes on for as long as it is read.
 *  - **one link**: at most `<per link>` reads a minute, whoever reads it (none: a link that many people open, in a campaign).
 */
final class CustomerLink
{
    /** How long an address that opened a link may read it whatever else comes from there. */
    private const int KNOWN_SECONDS = 3600;

    public function handle(Request $request, Closure $next, string $name, string $wrong, string $perLink = '0'): Response
    {
        $address = (string) $request->ip();
        // the token as the route reads it, not the path: that spells one token in many ways (%41 is A). It is a secret: never in a key
        $route = $request->route();
        $link = $name.':'.hash('sha256', $route instanceof Route ? $route->uri().'|'.implode('/', array_map(strval(...), $route->originalParameters())) : $request->path());
        $known = "customer-link-known:{$link}:{$address}";
        $guesses = "customer-link-wrong:{$name}:{$address}";

        $isKnown = Cache::has($known);
        if (! $isKnown) {
            // counted before the look-up and given back for a right one: guesses sent all at once don't slip through
            self::count($guesses, (int) $wrong);
        }
        if ((int) $perLink > 0) {
            self::count('customer-link:'.$link, (int) $perLink);
        }

        $response = $next($request);

        if ($response->getStatusCode() === 404) {
            if ($isKnown) {
                Cache::forget($known);
            }
        } elseif (! $isKnown) {
            RateLimiter::decrement($guesses);
            if ($response->getStatusCode() < 400) {
                Cache::put($known, true, self::KNOWN_SECONDS);
            }
        }

        return $response;
    }

    private static function count(string $key, int $max): void
    {
        if (RateLimiter::hit($key) > $max) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => max(1, RateLimiter::availableIn($key))]);
        }
    }
}
