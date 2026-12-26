<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/** What a new shop does before it confirms orders, in the order it does it (the seller's home page and Trik HQ). */
enum SetupStep: string
{
    case Email = 'email';
    case WhatsApp = 'whatsapp';
    case Template = 'template';
    case Store = 'store';
    case Confirmation = 'confirmation';
    case FirstOrder = 'first_order';
    case Team = 'team';
    case TwoFactor = 'two_factor';

    /** Optional steps don't hold a shop back from confirming orders. */
    public function optional(): bool
    {
        return $this === self::Team || $this === self::TwoFactor;
    }

    /** What a member needs to be told this step's state; null: it is about the person themselves. */
    public function permission(): ?string
    {
        return match ($this) {
            self::WhatsApp => 'whatsapp.numbers.view',
            self::Template => 'whatsapp.templates.view',
            self::Store => 'commerce.stores.view',
            self::Confirmation => 'confirmation.settings.view',
            self::FirstOrder => 'orders.orders.view',
            self::Team => 'workspace.members.view',
            self::Email, self::TwoFactor => null,
        };
    }

    /** The feature it is part of: off, and the step is not there to do. */
    public function feature(): ?string
    {
        return match ($this) {
            self::Store => 'commerce',
            self::Confirmation, self::FirstOrder => 'orders',
            default => null,
        };
    }
}
