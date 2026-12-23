<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Features;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Closure;

/**
 * A feature's version: a hash of its rule and its changes, so two people in Trik HQ never save over each other. A change
 * may send the version the person saw (`expected_version`): when the feature changed meanwhile nothing is saved and the
 * answer is 409 `feature-changed` with the feature as it is now (`current`). Every change to a feature runs in guard(),
 * one at a time per feature, whether it sends a version or not: the check holds until it commits.
 * Emergency off never waits for the current version: stopping a feature must always work.
 */
final class FeatureVersions
{
    /** A feature without a rule yet. */
    public const string NONE = 'none';

    public function __construct(private readonly FeatureBoard $board) {}

    /** @return array<string, string> feature => version, for the features with a rule */
    public static function all(): array
    {
        $versions = [];
        foreach (Catalog::select(<<<'SQL'
            select r.feature, md5(json_build_array(r.stage, r.seller_view, r.expected_at, r.paused_at, r.emergency_at,
                (select json_agg(json_build_array(c.id, c.at, c.scheduled, c.state, c.plans, c.percent, c.status) order by c.id)
                 from platform_feature_changes c where c.feature = r.feature))::text) as version
            from platform_feature_rules r
            SQL) as $row) {
            $r = get_object_vars($row);
            $versions[(string) $r['feature']] = (string) $r['version'];
        }

        return $versions;
    }

    /**
     * Runs a change to these features in one transaction, after checking the versions the person saw.
     *
     * @template T
     *
     * @param  array<string, string|null>  $expected  feature => the version seen, null to skip the check
     * @param  Closure(): T  $change
     * @return T
     *
     * @throws Problem 409 feature-changed
     */
    public function guard(array $expected, Closure $change): mixed
    {
        ksort($expected); // always locked in the same order

        return Catalog::transaction(function () use ($expected, $change): mixed {
            foreach (array_keys($expected) as $feature) {
                Catalog::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['feature-rule:'.$feature]);
            }
            $versions = array_filter($expected, is_string(...)) === [] ? [] : self::all();
            foreach ($expected as $feature => $version) {
                if ($version !== null && $version !== ($versions[$feature] ?? self::NONE)) {
                    throw Problem::make(409, 'feature-changed', 'Someone changed this feature after you opened it. Look at it again before you save.',
                        ['feature' => $feature, 'current' => $this->board->show($feature)]);
                }
            }

            return $change();
        });
    }
}
