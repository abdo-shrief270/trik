<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Realtime\Live;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Modules\Platform\Infrastructure\Models\AuditEvent;

/**
 * The platform audit log (ADR 0013 §7): who did what, to which tenant, why, from where. Called inside the action's
 * transaction for changes; the `platform.audit` middleware records every admin request (reads included). Never
 * put secrets or customer content in `data`.
 */
final class PlatformAudit
{
    public const string ON_BEHALF_HEADER = 'Cf-Access-Authenticated-User-Email';

    /**
     * @param  array{0: string, 1: string}|null  $target  [type, id]
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $request  what to keep of the request instead of method, path, IP and user agent
     *                                              (e.g. a seller's own action: their IP isn't staff's to keep)
     */
    public function record(
        string $action,
        string $actor,
        ?array $target = null,
        ?string $workspaceId = null,
        ?string $organizationId = null,
        ?string $reason = null,
        array $data = [],
        ?string $staffUserId = null,
        ?array $request = null,
    ): void {
        $context = app(StaffContext::class);
        $http = $request === null && ! app()->runningInConsole() ? app(Request::class) : null;
        $route = $request === null ? app(Request::class)->route() : null;
        // on a route that needs a fresh code (`platform.step-up`): the audit log's "needed step-up" filter (ui-refresh H19)
        $stepUp = $route instanceof Route && in_array('platform.step-up', $route->gatherMiddleware(), true);

        AuditEvent::query()->create([
            'at' => now(),
            'staff_user_id' => $staffUserId ?? ($actor === 'system' ? null : $context->userId()), // system work is nobody's
            'actor' => $actor,
            'action' => $action,
            'target_type' => $target[0] ?? null,
            'target_id' => $target[1] ?? null,
            'workspace_id' => $workspaceId,
            'organization_id' => $organizationId,
            'reason' => $reason !== null ? mb_substr($reason, 0, 1000) : null,
            'request' => ($stepUp ? ['step_up' => true] : []) + ($request ?? ($http === null ? ['via' => 'console'] : [
                'method' => $http->method(),
                'path' => '/'.ltrim($http->path(), '/'),
                'ip' => $http->ip(),
                'user_agent' => mb_substr((string) $http->userAgent(), 0, 255),
                'access_email' => $http->header(self::ON_BEHALF_HEADER),
            ])),
            'data' => $data,
        ]);
        if ($action !== 'request') { // a page read is a row as well, the audit page's own included
            Live::staff('audit');
        }
    }

    /** The keys of `data` that may be shown as a summary: plain facts, never free text, secrets or customer content. */
    public const array SUMMARY_KEYS = ['from', 'to', 'identity_checks', 'role', 'status'];

    /**
     * A short summary of an event's `data` for display (#515): only SUMMARY_KEYS, each a plain string of at most 200
     * characters (HQ renders it as text, never HTML). A map of booleans (identity_checks) lists its true keys. Null when
     * nothing applies.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>|null
     */
    public static function dataSummary(array $data): ?array
    {
        $out = [];
        foreach (self::SUMMARY_KEYS as $key) {
            $text = self::plain($data[$key] ?? null);
            if ($text !== null && $text !== '') {
                $out[$key] = mb_substr($text, 0, 200);
            }
        }

        return $out === [] ? null : $out;
    }

    private static function plain(mixed $v): ?string
    {
        return match (true) {
            is_string($v) => $v,
            is_int($v), is_float($v) => (string) $v,
            is_bool($v) => $v ? 'true' : 'false',
            is_array($v) && $v !== [] && array_is_list($v) => implode(', ', array_filter(array_map(fn (mixed $x): string => is_scalar($x) ? (string) $x : '', $v), fn (string $x): bool => $x !== '')),
            is_array($v) => implode(', ', array_map(strval(...), array_keys(array_filter($v, fn (mixed $x): bool => $x === true)))),
            default => null,
        };
    }
}
