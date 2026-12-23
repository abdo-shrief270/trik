<?php

declare(strict_types=1);

namespace App\Support\Features;

/**
 * What the resolver decided for one feature and one workspace, and the rule that decided it (FLAGS.md, "Who wins").
 * For staff (Trik HQ) and the code; sellers never see the rule, the percent or the reason.
 */
final readonly class Decision
{
    // the rules, in the order they are checked
    public const string EMERGENCY = 'emergency';       // stopped for the whole app

    public const string OVERRIDE = 'override';         // the workspace's own override (HQ), on or off

    public const string LAB = 'lab';                   // System Lab workspaces have everything

    public const string DEFAULT = 'default';           // config trik.features.* (no rule, or a rule that follows config)

    public const string OFF = 'off';                   // the feature's state is off

    public const string PICKED = 'picked';             // a picked customer

    public const string NOT_PICKED = 'not_picked';     // picked customers only, and not this one

    public const string PLAN = 'plan';                 // the workspace's plan includes it

    public const string NOT_IN_PLAN = 'not_in_plan';   // by plan, and this plan doesn't

    public const string EVERYONE = 'everyone';         // every workspace

    public const string WAITING = 'rollout_waiting';   // allowed, but outside the current percent step

    public const string NEEDS = 'needs';               // a feature it needs is off (detail: which)

    public function __construct(
        public bool $on,
        public string $rule,
        public ?string $detail = null,
        // when the feature last changed for this workspace's rule (a release, an override, a pick): "new since"
        public ?string $since = null,
    ) {}

    /** Decided by Trik HQ's rules (or an emergency off), not by config, an override or the lab. */
    public function byRule(): bool
    {
        return ! in_array($this->rule, [self::DEFAULT, self::OVERRIDE, self::LAB], true);
    }

    public function withNeed(string $need): self
    {
        return new self(false, self::NEEDS, $need, $this->since);
    }

    /** @return array{on: bool, rule: string, detail: string|null} */
    public function toArray(): array
    {
        return ['on' => $this->on, 'rule' => $this->rule, 'detail' => $this->detail];
    }
}
