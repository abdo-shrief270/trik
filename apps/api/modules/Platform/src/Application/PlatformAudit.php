<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Illuminate\Http\Request;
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
    ): void {
        $context = app(StaffContext::class);
        $request = app()->runningInConsole() ? null : app(Request::class);

        AuditEvent::query()->create([
            'at' => now(),
            'staff_user_id' => $staffUserId ?? $context->userId(),
            'actor' => $actor,
            'action' => $action,
            'target_type' => $target[0] ?? null,
            'target_id' => $target[1] ?? null,
            'workspace_id' => $workspaceId,
            'organization_id' => $organizationId,
            'reason' => $reason !== null ? mb_substr($reason, 0, 1000) : null,
            'request' => $request === null ? ['via' => 'console'] : [
                'method' => $request->method(),
                'path' => '/'.ltrim($request->path(), '/'),
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'access_email' => $request->header(self::ON_BEHALF_HEADER),
            ],
            'data' => $data,
        ]);
    }
}
