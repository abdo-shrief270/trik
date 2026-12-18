<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\WhatsApp\Application\MessageComposer;
use Modules\WhatsApp\Application\MessagePresenter;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Application\TemplateSendLimit;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

final class MessageController
{
    public function index(Request $request, string $number): JsonResponse
    {
        try {
            $contact = $request->filled('contact') ? PhoneNumber::fromString($request->string('contact')->toString(), $this->country())->digits : null;
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['contact' => [$e->getMessage()]]);
        }

        $page = Message::query()
            ->where('number_id', WhatsAppNumber::query()->findOrFail($number)->id)
            ->when($contact !== null, fn ($q) => $q->where('contact_phone', $contact))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        $shaped = app(MessagePresenter::class)->present($page->items());
        $i = 0;

        return CursorPage::response($page, function () use ($shaped, &$i): array {
            return $shaped[$i++];
        });
    }

    /**
     * A template counts against the workspace's `template-sends` limit and must be approved on the number (any
     * category: this is the API for integrations, the inbox is narrower).
     */
    public function store(Request $request, string $number, SendMessage $send, NumberTemplates $templates, TemplateSendLimit $limit, MessageComposer $composer): JsonResponse
    {
        $data = $request->validate(['to' => ['required', 'string', 'max:32'], ...OutgoingMessages::rules()]);

        try {
            $to = PhoneNumber::fromString($data['to'], $this->country());
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['to' => [$e->getMessage()]]);
        }

        $model = WhatsAppNumber::query()->findOrFail($number);
        [$message, $replyTo] = $composer->compose($data, $model->id, $to->digits, self::userId($request));
        if ($message instanceof TemplateMessage) {
            $limit->hit($request);
            $templates->ensureSendable($model, $message);
        }

        $row = $send->handle($model, $to, $message, $replyTo, self::userId($request));

        return response()->json(['data' => app(MessagePresenter::class)->one($row->refresh())], 202);
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }

    private function country(): string
    {
        return WorkspaceLocale::localCallingCode();
    }
}
