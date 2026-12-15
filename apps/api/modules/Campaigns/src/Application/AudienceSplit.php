<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Generator;

/**
 * Splits a streamed audience (chunks of recipients, read when asked for) at the first `$limit` recipients, in one pass:
 * head() yields today's part; rest() then yields everyone after it, continuing the same stream (the chunk that
 * straddles the split is cut in two). Memory stays flat: nothing is collected. Use head() fully before rest().
 */
final class AudienceSplit
{
    /** @var list<array{contact_id: string, phone: string}> */
    private array $carry = [];

    private int $taken = 0;

    /** @param Generator<int, list<array{contact_id: string, phone: string}>> $audience */
    public function __construct(private readonly Generator $audience, private readonly int $limit) {}

    /** @return Generator<int, list<string>> the first `$limit` recipients' phones */
    public function head(): Generator
    {
        while ($this->taken < $this->limit && $this->audience->valid()) {
            $chunk = $this->audience->current();
            $this->audience->next();
            $room = $this->limit - $this->taken;
            if (count($chunk) > $room) {
                $this->carry = array_slice($chunk, $room);
                $chunk = array_slice($chunk, 0, $room);
            }
            $this->taken += count($chunk);
            if ($chunk !== []) {
                yield array_column($chunk, 'phone');
            }
        }
    }

    /** @return Generator<int, list<array{contact_id: string, phone: string}>> everyone after the head */
    public function rest(): Generator
    {
        if ($this->carry !== []) {
            yield $this->carry;
            $this->carry = [];
        }
        while ($this->audience->valid()) {
            $chunk = $this->audience->current();
            $this->audience->next();
            if ($chunk !== []) {
                yield $chunk;
            }
        }
    }

    /** Recipients head() gave out. */
    public function taken(): int
    {
        return $this->taken;
    }
}
