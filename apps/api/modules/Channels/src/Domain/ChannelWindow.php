<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * When the business may write to someone on Messenger or Instagram (Meta's messaging policy): freely for 24 hours after
 * their last message; after that, a person (never an automation) may still answer with the human agent tag for up to 7
 * days, if the Meta app has that permission. The website chat has no window: the visitor reads replies when they come
 * back.
 */
final readonly class ChannelWindow
{
    public const int HOURS = 24;

    public const int HUMAN_AGENT_DAYS = 7;

    private function __construct(
        public bool $open,
        public ?DateTimeImmutable $closesAt,
        public ?DateTimeImmutable $humanAgentUntil,
    ) {}

    public static function at(Channel $channel, DateTimeInterface $now, ?DateTimeInterface $lastInboundAt, bool $humanAgentAllowed): self
    {
        if (! $channel->isMeta()) {
            return new self(true, null, null);
        }
        if ($lastInboundAt === null) {
            return new self(false, null, null);
        }
        $last = DateTimeImmutable::createFromInterface($lastInboundAt);
        $closes = $last->modify('+'.self::HOURS.' hours');
        $human = $humanAgentAllowed ? $last->modify('+'.self::HUMAN_AGENT_DAYS.' days') : null;

        return new self($closes > $now, $closes, $human !== null && $human > $now ? $human : null);
    }

    /** What a person may send now: `free` (any message), `human_agent` (with the tag), or null (nothing). */
    public function replyMode(): ?string
    {
        return match (true) {
            $this->open => 'free',
            $this->humanAgentUntil !== null => 'human_agent',
            default => null,
        };
    }

    /** @return array{open: bool, closes_at: string|null, human_agent_until: string|null} */
    public function toArray(): array
    {
        return [
            'open' => $this->open,
            'closes_at' => $this->closesAt?->format(DATE_ATOM),
            'human_agent_until' => $this->humanAgentUntil?->format(DATE_ATOM),
        ];
    }
}
