<?php

declare(strict_types=1);

namespace Modules\Platform\Domain;

/**
 * Whole flows through the product (ADR 0014 §3, #438). Each is a list of steps the check runs in order:
 *  - ['send', scenario]           send a Lab scenario through the real intake (a normal, traced run);
 *  - ['wait', condition, arg?...] wait until the effect is seen (or the step times out);
 *  - ['act', action]              do something only a lab workspace allows (move the confirmation clock forward).
 */
enum LabJourney: string
{
    case ShopifyConfirmed = 'shopify_cod_confirmed';
    case EasyOrdersConfirmed = 'easyorders_cod_confirmed';
    case AddressChange = 'address_change';
    case NoAnswer = 'no_answer';
    case Inbox = 'inbox';
    case StoreChanges = 'store_changes';

    public function label(): string
    {
        return match ($this) {
            self::ShopifyConfirmed => 'COD order confirmed (Shopify)',
            self::EasyOrdersConfirmed => 'COD order confirmed (EasyOrders)',
            self::AddressChange => 'Customer asks to change the order',
            self::NoAnswer => 'Customer never answers',
            self::Inbox => 'Customer messages reach the inbox',
            self::StoreChanges => 'Store updates, cancellation and privacy',
        };
    }

    /** @return list<list<string>> */
    public function steps(): array
    {
        $confirm = static fn (string $order): array => [
            ['send', $order], ['wait', 'run_passed'], ['wait', 'template_sent'],
            ['send', 'whatsapp.status_delivered'], ['wait', 'run_passed'],
            ['send', 'whatsapp.status_read'], ['wait', 'run_passed'],
            ['send', 'whatsapp.button_confirm'], ['wait', 'run_passed'],
            ['wait', 'order_status', 'confirmed'], ['wait', 'write_back', 'confirmed'],
        ];

        return match ($this) {
            self::ShopifyConfirmed => $confirm('shopify.order_created'),
            self::EasyOrdersConfirmed => $confirm('easyorders.order_created'),
            self::AddressChange => [
                ['send', 'shopify.order_created'], ['wait', 'run_passed'], ['wait', 'template_sent'],
                ['send', 'whatsapp.button_change'], ['wait', 'run_passed'],
                ['wait', 'confirmation', 'awaiting_change', 'change_menu'],
                ['send', 'whatsapp.button_change_items'], ['wait', 'run_passed'],
                ['send', 'whatsapp.text_ar'], ['wait', 'run_passed'],
                ['wait', 'confirmation', 'escalated', 'change_requested'],
            ],
            self::NoAnswer => [
                ['send', 'shopify.order_created'], ['wait', 'run_passed'], ['wait', 'template_sent'],
                ['act', 'fast_forward_until_escalated'],
                ['wait', 'confirmation', 'escalated', 'no_reply'],
            ],
            self::Inbox => [
                ['send', 'whatsapp.text_ar'], ['wait', 'run_passed'],
                ['send', 'whatsapp.image'], ['wait', 'run_passed'],
                ['send', 'whatsapp.voice_note'], ['wait', 'run_passed'],
                ['send', 'whatsapp.location'], ['wait', 'run_passed'],
            ],
            self::StoreChanges => [
                ['send', 'shopify.order_created'], ['wait', 'run_passed'],
                ['send', 'shopify.order_updated'], ['wait', 'run_passed'],
                ['send', 'shopify.order_cancelled'], ['wait', 'run_passed'],
                ['send', 'shopify.customers_data_request'], ['wait', 'run_passed'],
            ],
        };
    }

    /**
     * What a step shows in the report.
     *
     * @param  list<string>  $step
     */
    public static function describe(array $step): string
    {
        return match ($step[0]) {
            'send' => 'Send: '.(LabScenario::tryFrom($step[1])?->label() ?? $step[1]),
            'act' => 'Move the confirmation clock forward until it escalates',
            default => match ($step[1]) {
                'run_passed' => 'It went through the pipeline',
                'template_sent' => 'The confirmation template went out',
                'order_status' => "The order is {$step[2]}",
                'write_back' => "The store write-back ({$step[2]}) is recorded, not sent",
                'confirmation' => "The confirmation is {$step[2]} ({$step[3]})",
                default => $step[1],
            },
        };
    }
}
