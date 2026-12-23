<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

use Modules\Addresses\Domain\Governorate;

/**
 * A dynamic segment's filter (#75, #124): a group `{match: all|any, rules: [...]}` whose rules are conditions
 * `{field, op, value}` or nested groups (3 levels, 30 conditions in all). Fields and operators come from a fixed list
 * (FIELDS); custom fields are `attribute.<key>`. This class only checks the shape and normalises it: the SQL is built
 * from fixed fragments with every value bound (Application\SegmentCompiler), so nothing a seller types reaches SQL.
 * An empty top-level group matches every contact.
 */
final class SegmentDefinition
{
    public const int MAX_CONDITIONS = 30;

    public const int MAX_DEPTH = 3;

    public const int MAX_DAYS = 3650;

    private const array COMPARE = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'];

    /** field => [allowed ops, value kind] */
    public const array FIELDS = [
        'name' => [['contains', 'not_contains', 'exists', 'not_exists'], 'text'],
        'email' => [['contains', 'not_contains', 'exists', 'not_exists'], 'text'],
        'language' => [['eq', 'neq', 'exists', 'not_exists'], 'language'],
        'created' => [['within_days', 'before_days'], 'days'],
        'blocked' => [['is'], 'bool'],
        'tag' => [['has', 'not_has'], 'uuid'],
        'tier' => [['in', 'not_in'], 'tiers'],
        'flag' => [['has', 'not_has'], 'flag'],
        'consent.marketing' => [['is', 'is_not'], 'consent'],
        'consent.utility' => [['is', 'is_not'], 'consent'],
        'orders.count' => [self::COMPARE, 'count'],
        'orders.delivered_count' => [self::COMPARE, 'count'],
        'orders.total_value' => [self::COMPARE, 'money'],
        'orders.delivered_value' => [self::COMPARE, 'money'],
        'orders.last_order' => [['within_days', 'before_days'], 'days'],
        'orders.product' => [['bought', 'not_bought'], 'product'],
        'orders.governorate' => [['in', 'not_in'], 'governorates'],
        'cart.abandoned' => [['within_days'], 'days'],
        'engagement.last_message' => [['within_days', 'before_days', 'never'], 'days'],
    ];

    /** Ops that take no value. */
    public const array VALUELESS = ['exists', 'not_exists', 'never'];

    public const array ATTRIBUTE_OPS = ['eq', 'neq', 'contains', 'exists', 'not_exists', 'gt', 'gte', 'lt', 'lte'];

    public const array FLAGS = ['manual', 'refusals', 'high_risk_order', 'any'];

    /**
     * The customers list's filters (W10: `blocked`, `tier`, `flag`, `tag`, `consent[purpose]`) as a definition that
     * matches the same customers (all of them). The list's `q` and `phone` are a search, not a rule: left out.
     *
     * @param  array<string, mixed>  $filters
     * @return array{match: string, rules: list<array<string, mixed>>}
     */
    public static function fromListFilters(array $filters): array
    {
        $rules = [];
        if (array_key_exists('blocked', $filters) && $filters['blocked'] !== null) {
            $rules[] = ['field' => 'blocked', 'op' => 'is', 'value' => filter_var($filters['blocked'], FILTER_VALIDATE_BOOLEAN)];
        }
        if (is_string($filters['tier'] ?? null)) {
            $rules[] = ['field' => 'tier', 'op' => 'in', 'value' => [$filters['tier']]];
        }
        if (is_string($filters['flag'] ?? null)) {
            $rules[] = ['field' => 'flag', 'op' => 'has', 'value' => $filters['flag']];
        }
        if (is_string($filters['tag'] ?? null)) {
            $rules[] = ['field' => 'tag', 'op' => 'has', 'value' => strtolower($filters['tag'])];
        }
        foreach (['marketing', 'utility'] as $purpose) {
            $state = is_array($filters['consent'] ?? null) ? ($filters['consent'][$purpose] ?? null) : null;
            if (is_string($state)) {
                $rules[] = ['field' => 'consent.'.$purpose, 'op' => 'is', 'value' => $state];
            }
        }

        return ['match' => 'all', 'rules' => $rules];
    }

    /**
     * What is wrong with a definition, by path (`rules.0.value`), empty when valid.
     *
     * @return array<string, string>
     */
    public static function problems(mixed $definition): array
    {
        $problems = [];
        $count = 0;
        self::checkGroup($definition, '', 1, $problems, $count, true);
        if ($count > self::MAX_CONDITIONS) {
            $problems['rules'] ??= 'A segment has at most '.self::MAX_CONDITIONS.' conditions.';
        }

        return $problems;
    }

    /**
     * The definition as stored: only known keys, values in their canonical form (lists sorted and unique, texts
     * trimmed). Call on a valid definition.
     *
     * @param  array<string, mixed>  $definition
     * @return array{match: string, rules: list<array<string, mixed>>}
     */
    public static function normalize(array $definition): array
    {
        $rules = [];
        foreach (is_array($definition['rules'] ?? null) ? $definition['rules'] : [] as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            if (isset($rule['rules'])) {
                $rules[] = self::normalize($rule);

                continue;
            }
            $op = (string) $rule['op'];
            $out = ['field' => (string) $rule['field'], 'op' => $op];
            if (! in_array($op, self::VALUELESS, true)) {
                $value = $rule['value'] ?? null;
                if (is_array($value)) {
                    $value = array_values(array_unique(array_map(fn (mixed $v): string => is_string($v) ? trim($v) : (string) json_encode($v), $value)));
                    sort($value);
                } elseif (is_string($value)) {
                    $value = trim($value);
                }
                $out['value'] = $value;
            }
            $rules[] = $out;
        }

        return ['match' => ($definition['match'] ?? 'all') === 'any' ? 'any' : 'all', 'rules' => $rules];
    }

    /**
     * The custom attribute keys a definition names (checked against the workspace's schema by the caller).
     *
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    public static function attributeKeys(array $definition): array
    {
        $keys = [];
        foreach (self::conditions($definition) as $rule) {
            if (str_starts_with((string) $rule['field'], 'attribute.')) {
                $keys[] = substr((string) $rule['field'], strlen('attribute.'));
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Every condition, depth first.
     *
     * @param  array<string, mixed>  $definition
     * @return list<array<string, mixed>>
     */
    public static function conditions(array $definition): array
    {
        $out = [];
        foreach (is_array($definition['rules'] ?? null) ? $definition['rules'] : [] as $rule) {
            if (is_array($rule) && isset($rule['rules'])) {
                array_push($out, ...self::conditions($rule));
            } elseif (is_array($rule)) {
                $out[] = $rule;
            }
        }

        return $out;
    }

    /** @param array<string, string> $problems */
    private static function checkGroup(mixed $group, string $path, int $depth, array &$problems, int &$count, bool $top): void
    {
        $at = fn (string $key): string => $path === '' ? $key : "{$path}.{$key}";
        if (! is_array($group)) {
            $problems[$path === '' ? 'definition' : $path] = 'A group is an object with match and rules.';

            return;
        }
        if (array_diff(array_keys($group), ['match', 'rules']) !== []) {
            $problems[$path === '' ? 'definition' : $path] = 'A group has only match and rules.';
        }
        if (isset($group['match']) && ! in_array($group['match'], ['all', 'any'], true)) {
            $problems[$at('match')] = 'match is all or any.';
        }
        $rules = $group['rules'] ?? null;
        if (! is_array($rules) || ! array_is_list($rules) || ($rules === [] && ! $top)) {
            $problems[$at('rules')] = $top ? 'rules is a list (empty: every contact).' : 'A nested group needs at least one rule.';

            return;
        }
        foreach ($rules as $i => $rule) {
            $rulePath = $at("rules.{$i}");
            if (is_array($rule) && array_key_exists('rules', $rule)) {
                if ($depth >= self::MAX_DEPTH) {
                    $problems[$rulePath] = 'Groups nest at most '.self::MAX_DEPTH.' levels.';

                    continue;
                }
                self::checkGroup($rule, $rulePath, $depth + 1, $problems, $count, false);

                continue;
            }
            $count++;
            $problem = self::checkCondition($rule);
            if ($problem !== null) {
                $problems[$rulePath] = $problem;
            }
        }
    }

    private static function checkCondition(mixed $rule): ?string
    {
        if (! is_array($rule) || ! is_string($rule['field'] ?? null) || ! is_string($rule['op'] ?? null)) {
            return 'A condition needs a field and an op.';
        }
        if (array_diff(array_keys($rule), ['field', 'op', 'value']) !== []) {
            return 'A condition has only field, op and value.';
        }
        $field = $rule['field'];
        $op = $rule['op'];
        $value = $rule['value'] ?? null;

        if (str_starts_with($field, 'attribute.')) {
            if (preg_match('/^attribute\.[a-z][a-z0-9_]{0,39}$/', $field) !== 1) {
                return 'A custom field key is lower case letters, digits and _ (up to 40).';
            }
            if (! in_array($op, self::ATTRIBUTE_OPS, true)) {
                return "Unknown op \"{$op}\" for a custom field.";
            }
            if (in_array($op, self::VALUELESS, true)) {
                return null;
            }

            return (is_string($value) && $value !== '' && mb_strlen($value) <= 200) || is_int($value) || is_float($value)
                ? null : 'The value is a text of up to 200 characters or a number.';
        }

        if (! isset(self::FIELDS[$field])) {
            return "Unknown field \"{$field}\".";
        }
        [$ops, $kind] = self::FIELDS[$field];
        if (! in_array($op, $ops, true)) {
            return "Unknown op \"{$op}\" for {$field}.";
        }
        if (in_array($op, self::VALUELESS, true)) {
            return null;
        }

        return self::valueOk($kind, $value) ? null : "The value doesn't fit {$field}.";
    }

    private static function valueOk(string $kind, mixed $value): bool
    {
        return match ($kind) {
            'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 100,
            'language' => in_array($value, ContactLanguage::CODES, true),
            'days' => is_int($value) && $value >= 1 && $value <= self::MAX_DAYS,
            'bool' => is_bool($value),
            'uuid' => is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1,
            'tiers' => self::listOf($value, array_map(fn (ValueTier $t): string => $t->value, ValueTier::cases()), 3),
            'flag' => in_array($value, self::FLAGS, true),
            'consent' => in_array($value, array_map(fn (ConsentStatus $s): string => $s->value, ConsentStatus::cases()), true),
            'count' => is_int($value) && $value >= 0 && $value <= 100_000,
            'money' => is_int($value) && $value >= 0 && $value <= 100_000_000_000,
            'product' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255,
            'governorates' => self::listOf($value, array_map(fn (Governorate $g): string => $g->value, Governorate::cases()), 30),
            default => false,
        };
    }

    /** @param list<string> $allowed */
    private static function listOf(mixed $value, array $allowed, int $max): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value) && count($value) <= $max
            && array_filter($value, fn (mixed $v): bool => ! in_array($v, $allowed, true)) === [];
    }
}
