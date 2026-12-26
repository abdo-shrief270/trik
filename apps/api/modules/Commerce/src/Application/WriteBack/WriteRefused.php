<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

use RuntimeException;

/**
 * Trik won't make this change in the store, and trying again wouldn't help: a person does it there. `$reason` is what the
 * order's timeline explains (store_update_failed).
 */
final class WriteRefused extends RuntimeException
{
    /** The store's order isn't what it was when the change was agreed: never overwritten. */
    public const string CHANGED = 'changed-in-store';

    /** The store would ask the customer for another amount than the one agreed. */
    public const string TOTAL = 'total-differs';

    /** Shipped, cancelled or closed there. */
    public const string NOT_EDITABLE = 'not-editable';

    /** No product of the store, or more than one, is certainly the one agreed. */
    public const string PRODUCT = 'product-not-found';

    /** The seller approved Trik before it asked for this permission. */
    public const string SCOPE = 'missing-scope';

    /** The store never answered, after every retry. */
    public const string NO_ANSWER = 'no-answer';

    /** The store is no longer connected to Trik. */
    public const string DISCONNECTED = 'disconnected';

    /** The seller's own store has no webhook endpoint for this event. */
    public const string NO_WEBHOOK = 'no-webhook';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
