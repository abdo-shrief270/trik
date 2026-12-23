<?php

declare(strict_types=1);

namespace App\Support\Features;

/**
 * A feature's rule as it stands at one moment (FLAGS.md): its row in platform_feature_rules with every change in
 * platform_feature_changes whose time has come folded in, in time order. Dates are evaluated when read, so a release
 * happens at its minute even when the scheduler is down. A change made ahead of its time (`scheduled`) is held while
 * the feature is paused or all releases are paused; a change made "now" always applies.
 */
final readonly class Rule
{
    public const string STATE_DEFAULT = 'default';   // follow config trik.features.* (a rule kept only for its stage, view or emergency off)

    public const string STATE_OFF = 'off';

    public const string STATE_PICKED = 'picked';

    public const string STATE_PLANS = 'plans';

    public const string STATE_EVERYONE = 'everyone';

    public const array STATES = [self::STATE_DEFAULT, self::STATE_OFF, self::STATE_PICKED, self::STATE_PLANS, self::STATE_EVERYONE];

    /** How wide each state is (a need is never narrowed when "turn both on" widens it). */
    public const array WIDTH = [self::STATE_OFF => 0, self::STATE_PICKED => 1, self::STATE_PLANS => 2, self::STATE_DEFAULT => 2, self::STATE_EVERYONE => 3];

    public const array STAGES = ['internal', 'pilot', 'beta', 'live'];

    public const array SELLER_VIEWS = ['hidden', 'locked', 'coming_soon'];

    /**
     * @param  list<string>  $plans
     * @param  array{id: string, at: int, held: bool}|null  $next  the next change that will apply (held: waiting for a resume)
     */
    public function __construct(
        public string $feature,
        public string $state,
        public array $plans,
        public int $percent,
        public ?string $stage,
        public string $sellerView,
        public ?int $expectedAt,
        public ?int $pausedAt,
        public ?int $emergencyAt,
        public ?int $changedAt,
        public ?array $next,
        public bool $releasesPaused,
    ) {}

    /**
     * @param  array{stage: string|null, seller_view: string, expected_at: int|null, paused_at: int|null, emergency_at: int|null}  $row
     * @param  list<array{id: string, at: int, scheduled: bool, state: string|null, plans: list<string>|null, percent: int|null}>  $changes  in time order
     */
    public static function fold(string $feature, array $row, array $changes, ?int $releasesPausedAt, int $now): self
    {
        $holds = array_filter([$row['paused_at'], $releasesPausedAt], static fn (?int $t): bool => $t !== null);
        $hold = $holds === [] ? null : min($holds);

        $state = self::STATE_DEFAULT;
        $plans = [];
        $percent = 100;
        $changedAt = null;
        $next = null;
        foreach ($changes as $change) {
            $held = $change['scheduled'] && $hold !== null && $change['at'] > $hold;
            if ($change['at'] > $now || $held) {
                if ($next === null) {
                    $next = ['id' => $change['id'], 'at' => $change['at'], 'held' => $held];
                }

                continue;
            }
            $to = $change['percent'] ?? $percent;
            if ($change['scheduled'] && $to < $percent && in_array($state, [self::STATE_PLANS, self::STATE_EVERYONE], true)
                && ($change['state'] ?? $state) === $state && ($change['plans'] ?? $plans) == $plans) {
                // a step planned earlier never takes a feature back (after "everyone now"): only a roll back made now lowers it
                $to = $percent;
            }
            $state = $change['state'] ?? $state;
            $plans = $change['plans'] ?? $plans;
            $percent = $to;
            $changedAt = $change['at'];
        }

        return new self($feature, $state, $plans, $percent, $row['stage'], $row['seller_view'], $row['expected_at'],
            $row['paused_at'], $row['emergency_at'], $changedAt, $next, $releasesPausedAt !== null);
    }

    public function stoppedForEveryone(): bool
    {
        return $this->emergencyAt !== null;
    }
}
