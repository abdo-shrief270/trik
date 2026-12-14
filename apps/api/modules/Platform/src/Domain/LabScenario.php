<?php

declare(strict_types=1);

namespace Modules\Platform\Domain;

/**
 * What the System Lab can send (ADR 0014 §2). WhatsApp scenarios use the Cloud API envelope that Meta, 360dialog and
 * most BSPs deliver; store scenarios use each platform's own webhook format and signature.
 */
enum LabScenario: string
{
    case WhatsAppTextArabic = 'whatsapp.text_ar';
    case WhatsAppTextEnglish = 'whatsapp.text_en';
    case WhatsAppImage = 'whatsapp.image';
    case WhatsAppLocation = 'whatsapp.location';
    case WhatsAppVoiceNote = 'whatsapp.voice_note';
    case WhatsAppButtonConfirm = 'whatsapp.button_confirm';
    case WhatsAppButtonChange = 'whatsapp.button_change';
    case WhatsAppButtonChangeItems = 'whatsapp.button_change_items';
    case WhatsAppReaction = 'whatsapp.reaction';
    case WhatsAppStopWord = 'whatsapp.stop_word';
    case WhatsAppStatusDelivered = 'whatsapp.status_delivered';
    case WhatsAppStatusRead = 'whatsapp.status_read';
    case WhatsAppStatusFailed = 'whatsapp.status_failed';
    case ShopifyOrderCreated = 'shopify.order_created';
    case ShopifyOrderUpdated = 'shopify.order_updated';
    case ShopifyOrderCancelled = 'shopify.order_cancelled';
    case ShopifyDataRequest = 'shopify.customers_data_request';
    case EasyOrdersOrderCreated = 'easyorders.order_created';
    case EasyOrdersStatusUpdate = 'easyorders.order_status_update';

    public function source(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    /** What the trace follows: an inbound message, a status, a store order, or only the answer. */
    public function kind(): string
    {
        return match ($this) {
            self::WhatsAppStatusDelivered, self::WhatsAppStatusRead, self::WhatsAppStatusFailed => 'status',
            self::ShopifyDataRequest => 'answer',
            self::ShopifyOrderCreated, self::ShopifyOrderUpdated, self::ShopifyOrderCancelled,
            self::EasyOrdersOrderCreated, self::EasyOrdersStatusUpdate => 'order',
            default => 'message',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::WhatsAppTextArabic => 'Customer message (Arabic)',
            self::WhatsAppTextEnglish => 'Customer message (English)',
            self::WhatsAppImage => 'Customer photo with a caption',
            self::WhatsAppLocation => 'Customer location pin',
            self::WhatsAppVoiceNote => 'Customer voice note',
            self::WhatsAppButtonConfirm => 'Customer taps "Confirm" on the last message',
            self::WhatsAppButtonChange => 'Customer taps "Change" on the last message',
            self::WhatsAppButtonChangeItems => 'Customer picks "Items" in the change menu',
            self::WhatsAppReaction => 'Customer reacts to the last message',
            self::WhatsAppStopWord => 'Customer replies "إيقاف" (opts out of campaigns)',
            self::WhatsAppStatusDelivered => 'The last message was delivered',
            self::WhatsAppStatusRead => 'The last message was read',
            self::WhatsAppStatusFailed => 'The last message failed (Meta 131026)',
            self::ShopifyOrderCreated => 'Shopify: new COD order',
            self::ShopifyOrderUpdated => 'Shopify: the last order changed',
            self::ShopifyOrderCancelled => 'Shopify: the last order was cancelled',
            self::ShopifyDataRequest => 'Shopify: customer data request (privacy)',
            self::EasyOrdersOrderCreated => 'EasyOrders: new COD order',
            self::EasyOrdersStatusUpdate => 'EasyOrders: the last order changed status',
        };
    }

    /** Scenarios about "the last message Trik sent": they need one first. */
    public function needsOutbound(): bool
    {
        return in_array($this, [self::WhatsAppButtonConfirm, self::WhatsAppButtonChange, self::WhatsAppButtonChangeItems, self::WhatsAppReaction, self::WhatsAppStatusDelivered, self::WhatsAppStatusRead, self::WhatsAppStatusFailed], true);
    }
}
