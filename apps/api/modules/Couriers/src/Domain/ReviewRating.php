<?php

declare(strict_types=1);

namespace Modules\Couriers\Domain;

/**
 * The answers on the review request (#114). Their payload is "trik:r1:<rating>:<message id>", set by Trik when it
 * sends the request, so an answer maps back to exactly one order.
 */
enum ReviewRating: string
{
    case Good = 'good';
    case Okay = 'okay';
    case Bad = 'bad';

    public const PREFIX = 'trik:r1:';

    public function payload(string $messageId): string
    {
        return self::PREFIX.$this->value.':'.$messageId;
    }

    /** @return array{0: self, 1: string}|null the rating and message id, or null if this is not ours */
    public static function parse(?string $payload): ?array
    {
        if ($payload === null || preg_match('/^trik:r1:(good|okay|bad):([0-9a-f-]{36})$/', $payload, $m) !== 1) {
            return null;
        }

        return [self::from($m[1]), $m[2]];
    }
}
