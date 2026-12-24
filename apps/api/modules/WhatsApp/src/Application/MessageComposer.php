<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use InvalidArgumentException;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaStatus;
use Modules\Selling\Application\StockReplies;
use Modules\WhatsApp\Domain\Messages\CtaUrlMessage;
use Modules\WhatsApp\Domain\Messages\ListMessage;
use Modules\WhatsApp\Domain\Messages\MediaMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\ProductListMessage;
use Modules\WhatsApp\Domain\Messages\ProductMessage;
use Modules\WhatsApp\Domain\Messages\ReactionMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Turns a validated send request (OutgoingMessages::rules) into the message, for one customer on one number: the types
 * that need the conversation or the workspace (#65, #66) — a stored file, a reaction or a quoted reply to one of the
 * customer's messages, product cards from the Commerce catalogue — and the feature flags (`media`,
 * `interactive_messages`). Call inside the workspace.
 */
final class MessageComposer
{
    public function __construct(private readonly MediaLibrary $media, private readonly ProductCatalog $products, private readonly TenantContext $tenant) {}

    /**
     * @param  array<string, mixed>  $data  validated with OutgoingMessages::rules()
     * @return array{0: OutgoingMessage, 1: string|null} the message and the provider id of the message it quotes
     *
     * @throws Problem 422 (`validation-failed`, `feature-disabled`, `product-has-no-link`, `catalog-not-connected`), 409 for a file that can't be sent
     */
    public function compose(array $data, string $numberId, string $contactPhone, ?string $userId): array
    {
        $workspace = $this->tenant->require();
        $number = WhatsAppNumber::query()->findOrFail($numberId);
        $type = (string) $data['type'];
        if (in_array($type, OutgoingMessages::INTERACTIVE_TYPES, true) && ! Features::enabled('interactive_messages', $workspace)) {
            throw Problem::unprocessable('feature-disabled', 'Lists, link buttons and product cards are not turned on for this workspace.');
        }
        $needsMedia = $type === 'reaction' || is_string(data_get($data, 'media.file_id')) || is_string($data['reply_to_message_id'] ?? null);
        if ($needsMedia && ! Features::enabled('media', $workspace)) {
            throw Problem::unprocessable('feature-disabled', 'Files, reactions and quoted replies are not turned on for this workspace.');
        }

        $replyTo = is_string($data['reply_to'] ?? null) && $data['reply_to'] !== '' ? $data['reply_to'] : null;
        if (is_string($data['reply_to_message_id'] ?? null)) {
            $replyTo = $this->providerId($contactPhone, $data['reply_to_message_id'], 'reply_to_message_id');
        }

        try {
            $message = match (true) {
                $type === 'reaction' => new ReactionMessage(
                    $this->providerId($contactPhone, (string) data_get($data, 'reaction.message_id'), 'reaction.message_id'),
                    (string) (data_get($data, 'reaction.emoji') ?? ''),
                ),
                $type === 'product' => $this->product($number, (string) data_get($data, 'product.product_id'), $data),
                $type === 'products' => $this->productList($number, $this->productIds($data), $data),
                $type === 'media' && is_string(data_get($data, 'media.file_id')) => $this->file((string) data_get($data, 'media.file_id'), $data, $userId),
                default => OutgoingMessages::fromArray($data),
            };
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['message' => [$e->getMessage()]]);
        }

        return [$message, $replyTo];
    }

    /** The provider's id of one of this customer's messages (by Trik's id). */
    private function providerId(string $contactPhone, string $messageId, string $field): string
    {
        $id = Message::query()->where('contact_phone', $contactPhone)->whereKey($messageId)->value('provider_message_id');
        if (! is_string($id) || $id === '') {
            throw Problem::invalid([$field => ['That message is not part of this conversation, or was never delivered.']]);
        }

        return $id;
    }

    /** @param array<string, mixed> $data */
    private function file(string $fileId, array $data, ?string $userId): MediaMessage
    {
        $file = $this->media->find($fileId);
        // a message file of this workspace; an unsent upload only by whoever uploaded it (deposit proofs never)
        if ($file === null || $file->purpose !== MediaLibrary::PURPOSE_MESSAGE || ($file->messageId === null && $file->source === 'upload' && $file->uploadedBy !== $userId)) {
            throw Problem::invalid(['media.file_id' => ['No such file.']]);
        }
        match ($file->status) {
            MediaStatus::Infected => throw Problem::conflict('media-quarantined', 'A virus was found in this file: it can\'t be sent.'),
            MediaStatus::Failed => throw Problem::conflict('media-scan-failed', 'The file could not be checked for viruses, so it can\'t be sent.'),
            MediaStatus::Deleted => throw Problem::conflict('media-deleted', 'This file was removed when its retention period ended.'),
            default => null, // pending: queued now, sent once the scan says it is clean
        };
        $asked = data_get($data, 'media.kind');
        // the kind as stored; the send job sends an unconverted WebM voice recording as a document
        $kind = $asked === 'document' ? 'document' : $file->kind->value;
        $caption = data_get($data, 'media.caption');

        return new MediaMessage($kind, fileId: $file->id, caption: is_string($caption) && $caption !== '' ? $caption : null, filename: $file->filename);
    }

    /**
     * A product card: from the number's Meta catalogue when one is linked (WhatsApp shows the catalogue's picture and
     * price), else a link button to the product's page with its picture, name and price.
     *
     * @param  array<string, mixed>  $data
     */
    private function product(WhatsAppNumber $number, string $productId, array $data): OutgoingMessage
    {
        $product = $this->products->find([$productId])[0] ?? throw Problem::invalid(['product.product_id' => ['No such product in your stores.']]);
        $body = is_string($data['body'] ?? null) && $data['body'] !== '' ? $data['body'] : null;
        $footer = is_string($data['footer'] ?? null) && $data['footer'] !== '' ? $data['footer'] : null;
        $selling = $this->selling();
        $language = ($data['language'] ?? null) === 'en' ? 'en' : 'ar';

        // selling in chat (#219): a product that can't be sold isn't offered; the agent gets in-stock alternatives instead
        if ($selling && ProductCatalog::stockOf($product, null) !== null && (int) ProductCatalog::stockOf($product, null) <= 0) {
            throw Problem::unprocessable('out-of-stock', 'This product is out of stock: send the stock answer (Notify me) or an alternative.', [
                'alternatives' => StockReplies::brief($this->products->alternatives($product['id'])),
            ]);
        }
        $addToCart = $selling && $product['price'] !== null && (data_get($data, 'product.action') === 'add_to_cart'
            || (data_get($data, 'product.action') === null && ($product['source'] === 'builtin' || $product['url'] === null || ! str_starts_with($product['url'], 'https://'))));
        if ($number->catalog_id !== null && ! ($addToCart && $product['source'] === 'builtin')) {
            return new ProductMessage($number->catalog_id, $product['sku'] ?? $product['external_id'], $body, $footer);
        }
        if ($addToCart) {
            // a card with "Add to cart" (#213): the customer's tap fills the conversation's cart
            return StockReplies::productCard($product, null, $language, $body);
        }
        if ($product['url'] === null || ! str_starts_with($product['url'], 'https://')) {
            throw Problem::unprocessable('product-has-no-link', 'This product has no price and no web page (https) to send. Add one of them on the Products page, or in your store if the product comes from there.');
        }
        $price = $product['price'] === null ? null : WorkspaceLocale::money($product['price'], $product['currency'] ?? 'EGP', $language);
        $text = $body ?? trim(mb_substr($product['title'], 0, 900).($price !== null ? "\n".$price : ''));
        $image = $product['image_url'] !== null && str_starts_with($product['image_url'], 'https://') ? $product['image_url'] : null;
        $button = is_string(data_get($data, 'product.button')) && data_get($data, 'product.button') !== ''
            ? (string) data_get($data, 'product.button')
            : (string) trans('whatsapp::messages.view_product', [], $language);

        return new CtaUrlMessage($text, $button, $product['url'], $image === null ? mb_substr($product['title'], 0, 60) : null, $footer, $image);
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $data
     */
    private function productList(WhatsAppNumber $number, array $ids, array $data): ProductListMessage|ListMessage
    {
        $selling = $this->selling();
        if ($number->catalog_id === null && ! $selling) {
            throw Problem::unprocessable('catalog-not-connected', 'A list of products needs a Meta catalogue linked to the number (Settings → WhatsApp). Send one product as a card instead.');
        }
        $found = $this->products->find($ids);
        if (count($found) !== count(array_unique($ids))) {
            throw Problem::invalid(['products.product_ids' => ['Some of these products are not in your stores (or not active).']]);
        }
        $language = ($data['language'] ?? null) === 'en' ? 'en' : 'ar';
        if ($selling) {
            // stock-aware (#219): what can't be sold is left out of the list
            $found = array_values(array_filter($found, fn (array $p): bool => ProductCatalog::stockOf($p, null) === null || (int) ProductCatalog::stockOf($p, null) > 0));
            if ($found === []) {
                throw Problem::unprocessable('out-of-stock', 'None of these products is in stock.');
            }
        }
        $title = is_string(data_get($data, 'products.section_title')) && data_get($data, 'products.section_title') !== ''
            ? (string) data_get($data, 'products.section_title')
            : (string) trans('whatsapp::messages.products_section', [], $language);
        if ($number->catalog_id === null) {
            // no Meta catalogue (#213): a list of up to 10 products whose rows add to the customer's cart
            $list = StockReplies::productList($found, (string) $data['body'], $title, $language,
                is_string($data['header'] ?? null) && $data['header'] !== '' ? $data['header'] : null,
                is_string($data['footer'] ?? null) && $data['footer'] !== '' ? $data['footer'] : null);

            return $list ?? throw Problem::unprocessable('out-of-stock', 'None of these products can be sold now (out of stock or without a price).');
        }
        $header = is_string($data['header'] ?? null) && $data['header'] !== '' ? $data['header'] : $title;

        return new ProductListMessage($number->catalog_id, $header, (string) $data['body'],
            [['title' => $title, 'products' => array_map(fn (array $p): string => $p['sku'] ?? $p['external_id'], $found)]],
            is_string($data['footer'] ?? null) && $data['footer'] !== '' ? $data['footer'] : null);
    }

    /** Selling in chat (WP23) is on for the active workspace. */
    private function selling(): bool
    {
        return Features::enabled('chat_commerce', $this->tenant->require());
    }

    /**
     * The products of a `products` message: the ids given, or a collection's (#213, needs `chat_commerce`).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function productIds(array $data): array
    {
        $collection = data_get($data, 'products.collection_id');
        if (is_string($collection) && $collection !== '') {
            if (! $this->selling()) {
                throw Problem::unprocessable('feature-disabled', 'Collections are part of selling in chat, which is not turned on for this workspace.');
            }
            $rows = $this->products->collection($collection) ?? throw Problem::invalid(['products.collection_id' => ['No such collection.']]);
            if ($rows === []) {
                throw Problem::invalid(['products.collection_id' => ['This collection has no product for sale.']]);
            }

            return array_values(array_map(fn (array $p): string => $p['id'], $rows));
        }

        return array_values(array_map('strval', (array) data_get($data, 'products.product_ids', [])));
    }
}
