<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/**
 * What the seller lets the agent do with orders and the catalogue (#259, #260). Each maps to tools; a tool whose action
 * is not allowed is never offered to the model.
 */
enum AgentAction: string
{
    case OrderStatus = 'order_status';
    case ConfirmOrder = 'confirm_order';
    case CancelOrder = 'cancel_order';
    case EditOrder = 'edit_order';
    case CreateOrder = 'create_order';
    case Products = 'products';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $a): string => $a->value, self::cases());
    }

    /**
     * What a new agent may do: read only (status, products). Changes are opt-in.
     *
     * @return list<string>
     */
    public static function defaults(): array
    {
        return [self::OrderStatus->value, self::Products->value];
    }
}
