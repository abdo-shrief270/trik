<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\CtaUrlMessage;
use Modules\WhatsApp\Domain\Messages\ListMessage;
use Modules\WhatsApp\Domain\Messages\MediaMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\ProductListMessage;
use Modules\WhatsApp\Domain\Messages\ProductMessage;
use Modules\WhatsApp\Domain\Messages\ReactionMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;

/** The request shape of an outgoing message, shared by every endpoint that sends one. */
final class OutgoingMessages
{
    public const TYPES = ['text', 'template', 'buttons', 'media', 'list', 'cta_url', 'product', 'products', 'reaction'];

    /** Types behind the `interactive_messages` flag (#66); reply buttons were there before it. */
    public const INTERACTIVE_TYPES = ['list', 'cta_url', 'product', 'products'];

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
            'type' => ['required', 'in:'.implode(',', self::TYPES)],
            'reply_to' => ['nullable', 'string', 'max:128'],
            // a quoted reply by Trik's id of the customer's message (#65)
            'reply_to_message_id' => ['sometimes', 'nullable', 'uuid'],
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
            'body' => ['required_if:type,buttons,list,cta_url,products', 'string', 'max:4096'],
            'header' => ['sometimes', 'nullable', 'string', 'max:60'],
            'header_image' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'footer' => ['sometimes', 'nullable', 'string', 'max:60'],
            'media' => ['required_if:type,media', 'array'],
            'media.kind' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', MediaMessage::KINDS)],
            'media.link' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'media.id' => ['sometimes', 'nullable', 'string', 'max:128'],
            // a file uploaded to Trik (POST /v1/media), sent once it is scanned (#65)
            'media.file_id' => ['sometimes', 'nullable', 'uuid'],
            'media.caption' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'media.filename' => ['sometimes', 'nullable', 'string', 'max:160'],
            // interactive messages (#66)
            'list' => ['required_if:type,list', 'array'],
            'list.button' => ['required_if:type,list', 'string', 'max:20'],
            'list.sections' => ['required_if:type,list', 'list', 'min:1', 'max:10'],
            'list.sections.*.title' => ['sometimes', 'nullable', 'string', 'max:24'],
            'list.sections.*.rows' => ['required', 'list', 'min:1', 'max:'.ListMessage::MAX_ROWS],
            'list.sections.*.rows.*.id' => ['required', 'string', 'max:200'],
            'list.sections.*.rows.*.title' => ['required', 'string', 'max:24'],
            'list.sections.*.rows.*.description' => ['sometimes', 'nullable', 'string', 'max:72'],
            'cta' => ['required_if:type,cta_url', 'array'],
            'cta.text' => ['required_if:type,cta_url', 'string', 'max:20'],
            'cta.url' => ['required_if:type,cta_url', 'string', 'max:2000'],
            'product' => ['required_if:type,product', 'array'],
            'product.product_id' => ['required_if:type,product', 'uuid'],
            'product.button' => ['sometimes', 'nullable', 'string', 'max:20'],
            // selling in chat (#213, `chat_commerce`): a card with "Add to cart" instead of a link to the product's page
            'product.action' => ['sometimes', 'nullable', 'in:link,add_to_cart'],
            'products' => ['required_if:type,products', 'array'],
            // the products, or a collection of the catalogue (#213, `chat_commerce`)
            'products.product_ids' => ['exclude_unless:type,products', 'required_without:products.collection_id', 'list', 'min:1', 'max:'.ProductListMessage::MAX_PRODUCTS],
            'products.product_ids.*' => ['uuid'],
            'products.collection_id' => ['exclude_unless:type,products', 'sometimes', 'nullable', 'uuid'],
            'products.section_title' => ['sometimes', 'nullable', 'string', 'max:24'],
            // the language of the words Trik adds to a product card (its button, the section title): Arabic by default
            'language' => ['sometimes', 'nullable', 'in:ar,en'],
            'reaction' => ['required_if:type,reaction', 'array'],
            'reaction.message_id' => ['required_if:type,reaction', 'uuid'],
            'reaction.emoji' => ['present_if:type,reaction', 'nullable', 'string', 'max:32'],
        ];
    }

    /**
     * The message for the types that need nothing but the request (text, template, buttons, list, link button, media by
     * link or provider id). Media files, reactions and products need the conversation: MessageComposer.
     *
     * @param  array<string, mixed>  $data  validated with rules()
     *
     * @throws \InvalidArgumentException when the content is not valid for WhatsApp
     */
    public static function fromArray(array $data): OutgoingMessage
    {
        $str = fn (string $key): ?string => is_string(data_get($data, $key)) && data_get($data, $key) !== '' ? (string) data_get($data, $key) : null;

        return match ($data['type']) {
            'text' => new TextMessage((string) $data['text']),
            'template' => new TemplateMessage(
                (string) data_get($data, 'template.name'),
                (string) data_get($data, 'template.language'),
                array_values((array) data_get($data, 'template.components', [])),
            ),
            'buttons' => new ButtonsMessage((string) $data['body'], array_map('strval', (array) $data['buttons']), $str('header'), $str('footer'), $str('header_image')),
            'list' => new ListMessage((string) $data['body'], (string) data_get($data, 'list.button'), array_map(fn (array $section): array => [
                'title' => isset($section['title']) && is_string($section['title']) && $section['title'] !== '' ? $section['title'] : null,
                'rows' => array_map(fn (array $row): array => [
                    'id' => (string) $row['id'], 'title' => (string) $row['title'],
                    'description' => isset($row['description']) && is_string($row['description']) && $row['description'] !== '' ? $row['description'] : null,
                ], array_values((array) ($section['rows'] ?? []))),
            ], array_values((array) data_get($data, 'list.sections', []))), $str('header'), $str('footer')),
            'cta_url' => new CtaUrlMessage((string) $data['body'], (string) data_get($data, 'cta.text'), (string) data_get($data, 'cta.url'), $str('header'), $str('footer'), $str('header_image')),
            'media' => new MediaMessage(
                (string) data_get($data, 'media.kind'),
                $str('media.link'),
                $str('media.id'),
                $str('media.caption'),
                $str('media.filename'),
            ),
            default => throw new \InvalidArgumentException('This message needs its conversation: '.$data['type']),
        };
    }

    /** A short text for conversation lists: the text, caption, button body or template name. */
    public static function preview(OutgoingMessage $message): ?string
    {
        return match (true) {
            $message instanceof TextMessage => $message->body,
            $message instanceof ButtonsMessage => $message->body,
            $message instanceof ListMessage => $message->body,
            $message instanceof CtaUrlMessage => $message->body,
            $message instanceof ProductMessage => $message->body,
            $message instanceof ProductListMessage => $message->body,
            $message instanceof ReactionMessage => $message->emoji === '' ? null : $message->emoji,
            $message instanceof MediaMessage => $message->caption,
            $message instanceof TemplateMessage => $message->name,
            default => null,
        };
    }
}
