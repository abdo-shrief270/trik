<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use InvalidArgumentException;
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
use Modules\WhatsApp\Domain\PhoneNumber;

/** Builds Cloud API message bodies. 360dialog's v2 API accepts the same shape. */
final class CloudApiPayload
{
    /** @return array<string, mixed> */
    public static function message(PhoneNumber $to, OutgoingMessage $message, ?string $replyTo = null): array
    {
        $body = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to->digits,
            'type' => $message->type(),
            ...self::content($message),
        ];

        if ($replyTo !== null) {
            $body['context'] = ['message_id' => $replyTo];
        }

        return $body;
    }

    /** @return array<string, mixed>|null a text or image header */
    private static function header(?string $text, ?string $image): ?array
    {
        return match (true) {
            $text !== null => ['type' => 'text', 'text' => $text],
            $image !== null => ['type' => 'image', 'image' => ['link' => $image]],
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private static function content(OutgoingMessage $message): array
    {
        return match (true) {
            $message instanceof TextMessage => ['text' => ['body' => $message->body, 'preview_url' => $message->previewUrl]],
            $message instanceof TemplateMessage => ['template' => array_filter([
                'name' => $message->name,
                'language' => ['code' => $message->language],
                'components' => $message->components ?: null,
            ])],
            $message instanceof ButtonsMessage => ['interactive' => array_filter([
                'type' => 'button',
                // a stored file (headerImageFileId) has no header until the send job uploads it: the log shows none.
                // isset: a message queued by the release before has no such property (unserialized, uninitialised)
                'header' => isset($message->headerImageId) ? ['type' => 'image', 'image' => ['id' => $message->headerImageId]] : self::header($message->header, $message->headerImage),
                'body' => ['text' => $message->body],
                'footer' => $message->footer !== null ? ['text' => $message->footer] : null,
                'action' => ['buttons' => array_map(
                    fn (string|int $id, string $title): array => ['type' => 'reply', 'reply' => ['id' => (string) $id, 'title' => $title]],
                    array_keys($message->buttons),
                    array_values($message->buttons),
                )],
            ])],
            $message instanceof ListMessage => ['interactive' => array_filter([
                'type' => 'list',
                'header' => self::header($message->header, null),
                'body' => ['text' => $message->body],
                'footer' => $message->footer !== null ? ['text' => $message->footer] : null,
                'action' => ['button' => $message->button, 'sections' => array_map(fn (array $section): array => array_filter([
                    'title' => $section['title'] ?? null,
                    'rows' => array_map(fn (array $row): array => array_filter([
                        'id' => $row['id'], 'title' => $row['title'], 'description' => $row['description'] ?? null,
                    ], fn ($v) => $v !== null), $section['rows']),
                ], fn ($v) => $v !== null), $message->sections)],
            ])],
            $message instanceof CtaUrlMessage => ['interactive' => array_filter([
                'type' => 'cta_url',
                'header' => self::header($message->header, $message->headerImage),
                'body' => ['text' => $message->body],
                'footer' => $message->footer !== null ? ['text' => $message->footer] : null,
                'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => $message->displayText, 'url' => $message->url]],
            ])],
            $message instanceof ProductMessage => ['interactive' => array_filter([
                'type' => 'product',
                'body' => $message->body !== null ? ['text' => $message->body] : null,
                'footer' => $message->footer !== null ? ['text' => $message->footer] : null,
                'action' => ['catalog_id' => $message->catalogId, 'product_retailer_id' => $message->productRetailerId],
            ])],
            $message instanceof ProductListMessage => ['interactive' => array_filter([
                'type' => 'product_list',
                'header' => ['type' => 'text', 'text' => $message->header],
                'body' => ['text' => $message->body],
                'footer' => $message->footer !== null ? ['text' => $message->footer] : null,
                'action' => ['catalog_id' => $message->catalogId, 'sections' => array_map(fn (array $section): array => [
                    'title' => $section['title'],
                    'product_items' => array_map(fn (string $sku): array => ['product_retailer_id' => $sku], $section['products']),
                ], $message->sections)],
            ])],
            $message instanceof ReactionMessage => ['reaction' => ['message_id' => $message->messageId, 'emoji' => $message->emoji]],
            $message instanceof MediaMessage => [$message->kind => array_filter([
                'link' => $message->link,
                'id' => $message->mediaId,
                'caption' => in_array($message->kind, ['audio', 'sticker'], true) ? null : $message->caption,
                'filename' => $message->kind === 'document' ? $message->filename : null,
            ], fn ($v) => $v !== null)],
            default => throw new InvalidArgumentException('Unsupported message: '.$message::class),
        };
    }
}
