<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Tenancy\TenantContext;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Domain\OrderStatus;
use Modules\Selling\Application\Jobs\HandleShopperReply;
use Modules\Selling\Domain\ShopperReply;
use Modules\WhatsApp\Application\Events\MessageReceived;

/** Wires selling to WhatsApp replies and to orders (both events arrive inside the workspace). */
final class Listeners
{
    /** A tap on a selling button or list row: handled on the queue. Anything else is not ours. */
    public function messageReceived(MessageReceived $event): void
    {
        $payload = $event->message->replyId;
        if (! is_string($payload) || ! str_starts_with($payload, ShopperReply::PREFIX) || ShopperReply::parse($payload) === null) {
            return;
        }
        if (! EnsureFeatureEnabled::enabled('chat_commerce', $event->workspaceId)) {
            return;
        }
        app(TenantContext::class)->run($event->workspaceId, function () use ($payload, $event): void {
            // the inbound message's id makes a retried tap idempotent (an "add" is applied once)
            HandleShopperReply::dispatch($payload, $event->message->from, $event->messageId)->afterCommit();
        });
    }

    /** An order from a chat checkout was cancelled: its built-in stock comes back and its discount use is released. */
    public function orderChanged(OrderChanged $event): void
    {
        if ($event->change !== 'status_changed' || $event->to !== OrderStatus::Cancelled) {
            return;
        }
        app(TenantContext::class)->run($event->workspaceId, function () use ($event): void {
            app(Checkout::class)->orderCancelled($event->orderId);
        });
    }
}
