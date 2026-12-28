<?php

declare(strict_types=1);

namespace Modules\Orders\Infrastructure\Models;

use App\Support\Views\View;

/**
 * A saved view of the orders list or the confirmation board: a name and its filters.
 *
 * @property string $kind orders|board
 */
final class OrderView extends View
{
    protected $table = 'orders_saved_views';

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [...parent::toApi(), 'kind' => $this->kind];
    }
}
