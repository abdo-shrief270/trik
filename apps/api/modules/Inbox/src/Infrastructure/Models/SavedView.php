<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Models;

use App\Support\Views\View;

/**
 * A saved view of the inbox list (#57): a name, the list's filters and its order.
 *
 * @property string $sort newest | oldest_waiting (the list's `sort`)
 */
final class SavedView extends View
{
    protected $table = 'inbox_saved_views';

    protected $attributes = ['shared' => false, 'sort' => 'newest'];

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [...parent::toApi(), 'sort' => $this->sort];
    }
}
