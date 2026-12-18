<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Observability\Redactor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every AI action, kept (#259, #261): each tool the agent ran (with its input, result, and whether it was allowed) and
 * each assistant request a person made. Inputs and results are redacted (phones, emails, secret-looking keys) and cut
 * to a few kilobytes; customer messages are not copied here.
 */
final class AiAudit
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  'agent'|'person'  $actor
     * @param  'ok'|'refused'|'error'  $status
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $result
     */
    public function record(string $actor, string $action, string $status, ?string $code = null, array $input = [], array $result = [], ?string $answerId = null, ?string $conversationId = null, ?string $userId = null): string
    {
        $id = (string) Str::uuid7();
        DB::table('ai_actions')->insert([
            'id' => $id, 'workspace_id' => $this->tenant->require(), 'answer_id' => $answerId, 'conversation_id' => $conversationId,
            'actor' => $actor, 'user_id' => $userId, 'action' => mb_substr($action, 0, 32), 'status' => $status, 'code' => $code === null ? null : mb_substr($code, 0, 48),
            'input' => self::json($input), 'result' => self::json($result), 'created_at' => now(),
        ]);

        return $id;
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        $json = json_encode(Redactor::array($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';

        return strlen($json) > 4000 ? (string) json_encode(['truncated' => true, 'size' => strlen($json)]) : $json;
    }
}
