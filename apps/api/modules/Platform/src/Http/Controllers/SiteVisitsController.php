<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\SiteVisits;

/** The marketing site's own count of its visits (#177): the site adds to it, staff read it in Trik HQ. */
final class SiteVisitsController
{
    /**
     * Programs that say so themselves; the address and the user agent are read here and never kept. Not "bot" after "cu":
     * Cubot makes phones.
     */
    private const string BOTS = '/(?<!cu)bot(?:\b|_)|crawl|spider|slurp|externalhit|externalagent|headless|lighthouse|pagespeed|preview|monitor|curl|wget|python|okhttp|axios|node-fetch|go-http-client/i';

    /** Public, no sign-in. Always 204 for a well-formed event, counted or not: a visitor's page has nothing to do about it. */
    public function store(Request $request, SiteVisits $visits): Response
    {
        // a form or a plain-text post needs no preflight: any other site could add to the count from its visitors' browsers.
        // The type itself and not isJson(), which also takes `text/plain; x=/json`: browsers send that without a preflight
        if (strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) !== 'application/json') {
            throw Problem::make(415, 'json-required', 'Send the event as application/json.');
        }
        /** @var array{event: key-of<SiteVisits::EVENTS>, source?: string|null} $in */
        $in = $request->validate([
            'event' => ['required', 'string', Rule::in(array_keys(SiteVisits::EVENTS))],
            'source' => ['nullable', 'string', 'max:40', 'regex:'.SiteVisits::SOURCE],
        ]);
        if (! self::leaveOut($request)) {
            $visits->count($in['event'], $in['source'] ?? null);
        }

        return response()->noContent();
    }

    public function index(Request $request, SiteVisits $visits): JsonResponse
    {
        $days = $request->validate(['days' => ['sometimes', Rule::in(['7', '30'])]])['days'] ?? 7;

        return response()->json(['data' => $visits->report((int) $days)]);
    }

    /** Asked not to be tracked (the site doesn't even send then), or a program and not a person. */
    private static function leaveOut(Request $request): bool
    {
        $agent = (string) $request->userAgent();

        return $request->header('DNT') === '1' || $request->header('Sec-GPC') === '1' || $agent === '' || preg_match(self::BOTS, $agent) === 1;
    }
}
