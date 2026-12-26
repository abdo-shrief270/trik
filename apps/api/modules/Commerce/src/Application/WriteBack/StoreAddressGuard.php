<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

/**
 * Whether a fixed address may replace the store's (#344, #116): only while the store still has the address the order came
 * with, or the one Trik wrote before. An address somebody changed in the store since is never overwritten.
 */
final class StoreAddressGuard
{
    /**
     * @param  string|null  $original  the store's text the order came with (Address::$raw, at most 500 characters)
     * @param  list<string|null>  $current  the store's address now, in the parts and the order `$original` was made of
     * @param  list<string|null>  $target  what Trik would write: the same leading parts (the province isn't compared)
     * @return bool false: the store has it already
     */
    public static function mayReplace(string $orderId, ?string $original, array $current, array $target): bool
    {
        $written = self::written(array_slice($current, 0, count($target)));
        if ($written === self::written($target)) {
            return false;
        }
        $now = mb_substr(implode('، ', array_filter($current, fn (?string $v): bool => $v !== null && trim($v) !== '')), 0, 500);
        if (self::norm($now) === self::norm((string) $original) || WriteLog::said($orderId, 'address', $written)) {
            return true;
        }

        throw new WriteRefused(WriteRefused::CHANGED, 'The address was changed in the store too.');
    }

    /**
     * What WriteLog keeps of an address Trik wrote.
     *
     * @param  list<string|null>  $parts
     */
    public static function written(array $parts): string
    {
        return implode('|', array_map(fn (?string $v): string => self::norm((string) $v), $parts));
    }

    private static function norm(string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
    }
}
