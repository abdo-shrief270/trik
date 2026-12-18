<?php

declare(strict_types=1);

namespace Modules\Compliance\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Compliance\Application\DirectRequests;
use Modules\Compliance\Domain\RequestKind;
use Modules\Compliance\Domain\Verification;
use Modules\Compliance\Infrastructure\Models\PrivacyRequest;
use Modules\Workspaces\Application\AuditLog;

/**
 * Privacy requests for the workspace: those store platforms send (#333) and those customers make directly (#293), and
 * the data exports the seller hands over.
 */
final class PrivacyRequestController
{
    public function index(): JsonResponse
    {
        $requests = PrivacyRequest::query()->orderByDesc('created_at')->limit(100)->get();
        $overdue = PrivacyRequest::query()->where('status', '<>', 'done')->where('due_at', '<', now())->count();

        return response()->json([
            'data' => $requests->map(fn (PrivacyRequest $r): array => $this->present($r))->values(),
            'meta' => ['overdue' => $overdue],
        ]);
    }

    /** A customer's own request (#293), recorded by an owner or admin who verified them. */
    public function store(Request $request, DirectRequests $requests): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in([RequestKind::DataRequest->value, RequestKind::CustomerErase->value])],
            'phone' => ['required', 'string', 'max:40'],
            'verification' => ['required', 'array:method,reference'],
            'verification.method' => ['required', 'string', Rule::enum(Verification::class)],
            'verification.reference' => [
                Rule::requiredIf(fn (): bool => Verification::tryFrom((string) $request->input('verification.method'))?->needsReference() ?? false),
                'nullable', 'string', 'min:3', 'max:500',
            ],
        ]);

        /** @var array{method: string, reference?: string|null} $verification */
        $verification = $data['verification'];
        ['request' => $model, 'created' => $created] = $requests->record(
            RequestKind::from($data['kind']), $data['phone'], $verification, (string) $request->user()?->getAuthIdentifier(),
        );

        return response()->json(['data' => $this->present($model)], $created ? 201 : 200);
    }

    public function export(Request $request, string $privacyRequest, AuditLog $audit): JsonResponse
    {
        $model = Str::isUuid($privacyRequest) ? PrivacyRequest::query()->find($privacyRequest) : null;
        if ($model === null) {
            throw Problem::notFound('request-not-found', 'No such privacy request.');
        }
        if ($model->export === null || ($model->export_expires_at !== null && $model->export_expires_at->isPast())) {
            throw Problem::notFound('export-not-available', 'This request has no data export, or it has expired.');
        }

        $audit->workspace($model->workspace_id, 'compliance.export_downloaded', (string) $request->user()?->getAuthIdentifier(), null, ['request_id' => $model->id]);

        return response()->json(['data' => $model->export], 200, [
            'Content-Disposition' => 'attachment; filename="trik-data-request-'.$model->id.'.json"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(PrivacyRequest $r): array
    {
        return [
            'id' => $r->id,
            'kind' => $r->kind->value,
            'origin' => $r->origin,
            'origin_ref' => $r->origin_ref,
            'status' => $r->status,
            'result' => (object) $r->result,
            'export_available' => $r->export !== null && ($r->export_expires_at === null || $r->export_expires_at->isFuture()),
            'export_expires_at' => $r->export_expires_at?->toIso8601String(),
            'created_at' => $r->created_at->toIso8601String(),
            'completed_at' => $r->completed_at?->toIso8601String(),
            // direct requests (#293): who recorded it, how the requester was verified, the deadline
            'requested_by' => $r->requested_by,
            'verification_method' => $r->verification['method'] ?? null,
            'due_at' => $r->due_at?->toIso8601String(),
            'overdue' => $r->due_at !== null && $r->status !== 'done' && $r->due_at->isPast(),
        ];
    }
}
