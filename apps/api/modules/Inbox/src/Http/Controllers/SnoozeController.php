<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Inbox\Application\ConversationPresenter;
use Modules\Inbox\Application\ManageConversation;
use Modules\Inbox\Domain\SnoozeTime;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Workspaces\Application\WorkspaceLocale;

/** Snooze (#67): hidden from the open list until a time, or until the customer writes. */
final class SnoozeController
{
    public function store(Request $request, string $conversation, ManageConversation $manage, ConversationPresenter $presenter, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        $data = $request->validate(self::rules());
        $until = self::until($data, $locale->timezone($tenant->require()));
        $model = Conversation::query()->findOrFail($conversation);

        return response()->json(['data' => $presenter->one($manage->snooze($model, $until, ConversationController::userId($request)))]);
    }

    public function destroy(string $conversation, ManageConversation $manage, ConversationPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one($manage->unsnooze(Conversation::query()->findOrFail($conversation)))]);
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'until' => ['required_without:preset', 'nullable', 'string', 'max:40'],
            'preset' => ['required_without:until', 'nullable', 'in:'.implode(',', SnoozeTime::PRESETS)],
        ];
    }

    /** @param array<string, mixed> $data */
    public static function until(array $data, string $timezone): DateTimeImmutable
    {
        try {
            $preset = isset($data['preset']) && is_string($data['preset']) ? $data['preset'] : null;
            $until = isset($data['until']) && is_string($data['until']) ? $data['until'] : null;

            return SnoozeTime::resolve($until, $preset, $timezone, now());
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid([isset($data['preset']) ? 'preset' : 'until' => [$e->getMessage()]]);
        }
    }
}
