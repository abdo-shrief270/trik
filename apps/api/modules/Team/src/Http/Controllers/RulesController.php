<?php

declare(strict_types=1);

namespace Modules\Team\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Team\Application\InboxRules;
use Modules\Team\Domain\AssignmentStrategy;

/** Working hours, assignment, auto-away, welcome and away messages, response targets (one settings resource). */
final class RulesController
{
    public function show(InboxRules $rules): JsonResponse
    {
        return response()->json(['data' => $rules->show()]);
    }

    public function update(Request $request, InboxRules $rules): JsonResponse
    {
        $text = ['sometimes', 'nullable', 'string', 'max:'.InboxRules::MAX_MESSAGE_LENGTH];
        $minutes = ['sometimes', 'nullable', 'integer', 'between:1,10080'];
        $data = $request->validate([
            'hours' => ['sometimes', 'array:enabled,days,closures'],
            'hours.enabled' => ['sometimes', 'boolean'],
            'hours.days' => ['sometimes', 'array'],
            'hours.closures' => ['sometimes', 'array', 'max:100'],
            'assignment' => ['sometimes', 'array:strategy,reassign_offline,reassign_manual,default_capacity'],
            'assignment.strategy' => ['sometimes', Rule::enum(AssignmentStrategy::class)],
            'assignment.reassign_offline' => ['sometimes', 'boolean'],
            'assignment.reassign_manual' => ['sometimes', 'boolean'],
            'assignment.default_capacity' => ['sometimes', 'nullable', 'integer', 'between:1,1000'],
            'auto_away_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,240'],
            'messages' => ['sometimes', 'array:welcome,away,cooldown_hours'],
            'messages.cooldown_hours' => ['sometimes', 'integer', 'between:1,168'],
            'messages.welcome' => ['sometimes', 'array:enabled,text'],
            'messages.welcome.enabled' => ['sometimes', 'boolean'],
            'messages.welcome.text' => ['sometimes', 'array:ar,en'],
            'messages.welcome.text.ar' => $text,
            'messages.welcome.text.en' => $text,
            'messages.away' => ['sometimes', 'array:enabled,text'],
            'messages.away.enabled' => ['sometimes', 'boolean'],
            'messages.away.text' => ['sometimes', 'array:ar,en'],
            'messages.away.text.ar' => $text,
            'messages.away.text.en' => $text,
            'response_targets' => ['sometimes', 'array:first_response_minutes,next_response_minutes,business_hours'],
            'response_targets.first_response_minutes' => $minutes,
            'response_targets.next_response_minutes' => $minutes,
            'response_targets.business_hours' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $rules->update($data, (string) $request->user()?->getAuthIdentifier())]);
    }
}
