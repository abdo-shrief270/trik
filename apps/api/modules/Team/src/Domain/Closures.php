<?php

declare(strict_types=1);

namespace Modules\Team\Domain;

use InvalidArgumentException;

/** Holidays and other closed days (#59): whole local days, `from` to `to` inclusive, in the workspace's time zone. */
final readonly class Closures
{
    public const int MAX = 100;

    /** @param list<array{from: string, to: string, name: string|null}> $days */
    private function __construct(private array $days) {}

    /**
     * @param  array<mixed>  $list  [{"from": "2026-12-25", "to": "2026-12-26", "name": "…"}]
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $list): self
    {
        if (! array_is_list($list) || count($list) > self::MAX) {
            throw new InvalidArgumentException('Give a list of at most '.self::MAX.' closures.');
        }
        $days = [];
        foreach ($list as $item) {
            $from = is_array($item) ? ($item['from'] ?? null) : null;
            $to = is_array($item) ? ($item['to'] ?? $from) : null;
            $name = is_array($item) ? ($item['name'] ?? null) : null;
            if (! self::isDate($from) || ! self::isDate($to) || $to < $from) {
                throw new InvalidArgumentException('Each closure needs "from" (and optionally "to") as YYYY-MM-DD, from on or before to.');
            }
            if ($name !== null && (! is_string($name) || mb_strlen($name) > 80)) {
                throw new InvalidArgumentException('A closure\'s name is text of at most 80 characters.');
            }
            /** @var string $from */
            /** @var string $to */
            $days[] = ['from' => $from, 'to' => $to, 'name' => $name === null || trim($name) === '' ? null : trim($name)];
        }
        usort($days, fn (array $a, array $b): int => $a['from'] <=> $b['from']);

        return new self($days);
    }

    /** @return list<array{from: string, to: string, name: string|null}> */
    public function toArray(): array
    {
        return $this->days;
    }

    /** Is this local date (YYYY-MM-DD) closed? */
    public function covers(string $date): bool
    {
        foreach ($this->days as $d) {
            if ($date >= $d['from'] && $date <= $d['to']) {
                return true;
            }
        }

        return false;
    }

    private static function isDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
