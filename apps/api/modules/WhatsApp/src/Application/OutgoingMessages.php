<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\MediaMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;

/** The request shape of an outgoing message, shared by every endpoint that sends one. */
final class OutgoingMessages
{
    /**
     * Meta's template names: lowercase letters, digits and underscores (sends and TemplateController::store). `\z`, not
     * `$`, which also matches before a trailing new line.
     */
    public const TEMPLATE_NAME = '/^[a-z0-9_]{1,512}\z/';

    /**
     * Template values as WhatsApp accepts them: no control characters (new lines, tabs) and never more than 4 spaces
     * in a row (Meta rejects those with 132018, after we have queued the message), within the body's 32,768 characters.
     */
    public const TEMPLATE_TEXT = '/[\x00-\x1F\x7F]| {5,}/';

    /**
     * A value made acceptable for a template parameter (the rule TEMPLATE_TEXT checks): control characters (new lines,
     * tabs…) become a space, 5+ spaces in a row become 4, then trimmed. For values Trik fills in itself (customer
     * names, order numbers and amounts from stores), where refusing isn't an option; the inbox picker cleans the same way.
     */
    public static function cleanTemplateText(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);

        return trim((string) preg_replace('/ {5,}/', '    ', $value));
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'type' => ['required', 'in:text,template,buttons,media'],
            'reply_to' => ['nullable', 'string', 'max:128'],
            'text' => ['required_if:type,text', 'string', 'max:4096'],
            'template' => ['required_if:type,template', 'array'],
            'template.name' => ['required_if:type,template', 'string', 'regex:'.self::TEMPLATE_NAME],
            'template.language' => ['required_if:type,template', 'string', 'max:16'],
            // `list` and `required_array_keys`, not `array`: with nested rules, `array` would drop every key not named
            // here from the validated data (type, sub_type, index, payload…), and those go to WhatsApp as they are
            'template.components' => ['sometimes', 'list', 'max:20'],
            'template.components.*' => ['required_array_keys:type'],
            'template.components.*.parameters' => ['sometimes', 'list', 'max:100'],
            'template.components.*.parameters.*' => ['required_array_keys:type'],
            'template.components.*.parameters.*.text' => ['sometimes', 'string', 'max:32768', 'not_regex:'.self::TEMPLATE_TEXT],
            'buttons' => ['required_if:type,buttons', 'array'],
            'body' => ['required_if:type,buttons', 'string', 'max:1024'],
            'media' => ['required_if:type,media', 'array'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     *
     * @throws \InvalidArgumentException when the content is not valid for WhatsApp
     */
    public static function fromArray(array $data): OutgoingMessage
    {
        return match ($data['type']) {
            'text' => new TextMessage((string) $data['text']),
            'template' => new TemplateMessage(
                (string) data_get($data, 'template.name'),
                (string) data_get($data, 'template.language'),
                array_values((array) data_get($data, 'template.components', [])),
            ),
            'buttons' => new ButtonsMessage((string) $data['body'], array_map('strval', (array) $data['buttons'])),
            default => new MediaMessage(
                (string) data_get($data, 'media.kind'),
                data_get($data, 'media.link'),
                data_get($data, 'media.id'),
                data_get($data, 'media.caption'),
                data_get($data, 'media.filename'),
            ),
        };
    }

    /** A short text for conversation lists: the text, caption, button body or template name. */
    public static function preview(OutgoingMessage $message): ?string
    {
        return match (true) {
            $message instanceof TextMessage => $message->body,
            $message instanceof ButtonsMessage => $message->body,
            $message instanceof MediaMessage => $message->caption,
            $message instanceof TemplateMessage => $message->name,
            default => null,
        };
    }
}
