<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Modules\Orders\Infrastructure\Models\Order;

/** Orders and their branch (#291), for Team's routing: the branch of a customer's latest routed order. */
final class OrderBranches
{
    public function latestBranchOf(string $contactId): ?string
    {
        $branch = Order::query()->where('contact_id', $contactId)->whereNotNull('branch_id')
            ->orderByDesc('placed_at')->orderByDesc('id')->value('branch_id');

        return is_string($branch) ? $branch : null;
    }
}
