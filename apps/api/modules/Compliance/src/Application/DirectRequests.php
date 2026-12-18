<?php

declare(strict_types=1);

namespace Modules\Compliance\Application;

use App\Support\Http\Problem;
use App\Support\Privacy\DataSubject;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Compliance\Application\Jobs\ProcessPrivacyRequest;
use Modules\Compliance\Domain\RequestKind;
use Modules\Compliance\Domain\Verification;
use Modules\Compliance\Infrastructure\Models\PrivacyRequest;
use Modules\WhatsApp\Application\MessageHistory;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Direct privacy requests (#293): a customer asks the seller, over WhatsApp, email or in person, for the data Trik holds
 * about them or to be forgotten; an owner or admin records it here. How the requester was verified is required and kept
 * (encrypted): a request in the customer's own WhatsApp chat is checked against the messages (they wrote from that
 * number in the last 30 days); any other way needs a note of what was checked. The answer is due within
 * `compliance.sla_days` (30, what most privacy laws give). The same person asking again while a request is open gets
 * that request back (idempotent); the work is the same job as a store's request (ProcessPrivacyRequest), inside the
 * workspace and on its shard, and is audited.
 */
final class DirectRequests
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly MessageHistory $messages,
        private readonly WorkspaceLocale $locale,
    ) {}

    /**
     * @param  array{method: string, reference?: string|null}  $verification
     * @return array{request: PrivacyRequest, created: bool}
     */
    public function record(RequestKind $kind, string $phone, array $verification, string $actorId): array
    {
        if ($kind !== RequestKind::DataRequest && $kind !== RequestKind::CustomerErase) {
            throw Problem::invalid(['kind' => ['A direct request is a data_request or a customer_erase.']]);
        }
        $workspaceId = $this->tenant->require();
        try {
            $digits = PhoneNumber::fromString($phone, $this->locale->callingCode($workspaceId))->digits;
        } catch (InvalidArgumentException) {
            throw Problem::invalid(['phone' => ['Not a valid phone number.']]);
        }

        $method = Verification::from($verification['method']);
        $checked = [];
        if ($method === Verification::WhatsAppChat) {
            $at = $this->messages->lastInboundAt($digits, 30);
            if ($at === null) {
                throw Problem::unprocessable('requester-not-verified', 'This number has not written to you on WhatsApp in the last 30 days: verify the requester another way and describe how.');
            }
            $checked = ['last_message_at' => $at->toIso8601String()];
        }
        $hash = hash_hmac('sha256', $workspaceId.'|'.$digits, (string) config('app.key'));

        return DB::transaction(function () use ($kind, $digits, $method, $verification, $checked, $hash, $actorId, $workspaceId): array {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['compliance-direct:'.$workspaceId.':'.$hash]);
            $open = PrivacyRequest::query()->where('subject_hash', $hash)->where('kind', $kind->value)
                ->whereNotIn('status', ['done', 'failed'])->first();
            if ($open !== null) {
                return ['request' => $open, 'created' => false];
            }

            $request = PrivacyRequest::query()->create([
                'kind' => $kind,
                'origin' => 'direct',
                'origin_ref' => null,
                'delivery_id' => 'direct:'.Str::uuid7(),
                'subject' => (new DataSubject(phones: [$digits], erase: $kind === RequestKind::CustomerErase))->toArray(),
                'status' => 'pending',
                'result' => [],
                'requested_by' => $actorId,
                'verification' => array_filter(['method' => $method->value, 'reference' => $verification['reference'] ?? null, 'checked' => $checked ?: null], fn (mixed $v): bool => $v !== null),
                'due_at' => now()->addDays(max(1, (int) config('compliance.sla_days', 30))),
                'subject_hash' => $hash,
            ]);

            $this->audit->workspace($workspaceId, 'compliance.request_received', $actorId, null, [
                'request_id' => $request->id, 'kind' => $kind->value, 'origin' => 'direct', 'verification' => $method->value,
            ]);
            ProcessPrivacyRequest::dispatch($workspaceId, $request->id)->afterCommit();

            return ['request' => $request, 'created' => true];
        });
    }
}
