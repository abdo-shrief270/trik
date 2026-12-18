<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/**
 * One condition: `{field, op, value}`, used as an entry condition (all must hold) and by branch steps. Fields read the
 * run's facts (Application\Facts loads only what the conditions name). Validation and evaluation are pure.
 */
final class Condition
{
    /** field => [allowed ops, value kind] */
    private const array FIELDS = [
        'contact.language' => [['eq', 'neq'], 'language'],
        'contact.tag' => [['has', 'not_has'], 'uuid'],
        'contact.tier' => [['eq', 'neq'], 'tier'],
        'contact.orders' => [['eq', 'gte', 'lte'], 'int'],
        'contact.marketing_consent' => [['is'], 'bool'],
        // a dynamic segment of the workspace (#75, Contacts' Segments): the customer is in it now, or not
        'contact.segment' => [['member', 'not_member'], 'uuid'],
        'order.status' => [['eq', 'neq', 'in'], 'status'],
        'order.total' => [['gte', 'lte'], 'int'],
        'order.payment' => [['eq', 'neq'], 'payment'],
        'conversation.window_open' => [['is'], 'bool'],
        'time.business_hours' => [['is'], 'bool'],
        // the button or list row the customer chose (#66), on runs a reply started
        'message.reply_id' => [['eq', 'neq', 'in'], 'reply_id'],
    ];

    private const array ATTRIBUTE_OPS = ['eq', 'neq', 'contains', 'exists', 'not_exists'];

    private const array ORDER_STATUSES = ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship', 'shipped', 'delivered', 'returned', 'cancelled'];

    /**
     * @param  mixed  $condition  as decoded from JSON
     * @return list<string> what is wrong (empty when valid)
     */
    public static function problems(mixed $condition): array
    {
        if (! is_array($condition) || ! is_string($condition['field'] ?? null) || ! is_string($condition['op'] ?? null)) {
            return ['A condition needs a field and an op.'];
        }
        $field = $condition['field'];
        $op = $condition['op'];
        $value = $condition['value'] ?? null;

        if (str_starts_with($field, 'contact.attribute.')) {
            if (preg_match('/^contact\.attribute\.[a-z0-9_]{1,40}$/', $field) !== 1) {
                return ['An attribute key is lower case letters, digits and _ (up to 40).'];
            }
            if (! in_array($op, self::ATTRIBUTE_OPS, true)) {
                return ["Unknown op \"{$op}\" for an attribute."];
            }
            if (in_array($op, ['exists', 'not_exists'], true)) {
                return [];
            }

            return is_string($value) && mb_strlen($value) <= 200 ? [] : ['The value is a text of up to 200 characters.'];
        }

        if (! isset(self::FIELDS[$field])) {
            return ["Unknown field \"{$field}\"."];
        }
        [$ops, $kind] = self::FIELDS[$field];
        if (! in_array($op, $ops, true)) {
            return ["Unknown op \"{$op}\" for {$field}."];
        }
        if ($op === 'in') {
            return is_array($value) && $value !== [] && count($value) <= 10 && array_filter($value, fn (mixed $v): bool => ! self::valueOk($kind, $v)) === []
                ? [] : [$kind === 'reply_id' ? 'The value is a list of up to 10 button or row ids.' : 'The value is a list of order statuses.'];
        }

        return self::valueOk($kind, $value) ? [] : ["The value doesn't fit {$field}."];
    }

    /**
     * @param  array{field: string, op: string, value?: mixed}  $condition  a valid condition
     * @param  array<string, mixed>  $facts  by field (contact.attributes: the attributes map; contact.tags: the tag ids)
     */
    public static function holds(array $condition, array $facts): bool
    {
        $field = $condition['field'];
        $op = $condition['op'];
        $value = $condition['value'] ?? null;

        if (str_starts_with($field, 'contact.attribute.')) {
            $attributes = is_array($facts['contact.attributes'] ?? null) ? $facts['contact.attributes'] : [];
            $actual = $attributes[substr($field, strlen('contact.attribute.'))] ?? null;
            $actual = $actual === null ? null : TextNormalizer::fold(is_scalar($actual) ? (string) $actual : '');
            $expected = TextNormalizer::fold(is_string($value) ? $value : '');

            return match ($op) {
                'exists' => $actual !== null && $actual !== '',
                'not_exists' => $actual === null || $actual === '',
                'eq' => $actual === $expected,
                'neq' => $actual !== $expected,
                'contains' => $actual !== null && $expected !== '' && str_contains($actual, $expected),
                default => false,
            };
        }

        if ($field === 'contact.segment') {
            $member = ($facts['contact.segment:'.(is_string($value) ? strtolower($value) : '')] ?? false) === true;

            return $op === 'member' ? $member : ! $member;
        }

        if ($field === 'contact.tag') {
            $tags = is_array($facts['contact.tags'] ?? null) ? $facts['contact.tags'] : [];
            $has = in_array($value, $tags, true);

            return $op === 'has' ? $has : ! $has;
        }

        if (! array_key_exists($field, $facts) || $facts[$field] === null) {
            // nothing to compare (no order on this run): only a "not equal" holds
            return $op === 'neq';
        }
        $actual = $facts[$field];

        return match ($op) {
            'eq' => $actual === $value,
            'neq' => $actual !== $value,
            'is' => $actual === $value,
            'in' => is_array($value) && in_array($actual, $value, true),
            'gte' => is_int($actual) && is_int($value) && $actual >= $value,
            'lte' => is_int($actual) && is_int($value) && $actual <= $value,
            default => false,
        };
    }

    /**
     * @param  list<array{field: string, op: string, value?: mixed}>  $conditions
     * @return list<string> the facts these conditions need
     */
    public static function fieldsOf(array $conditions): array
    {
        $out = [];
        foreach ($conditions as $c) {
            $out[] = match (true) {
                str_starts_with($c['field'], 'contact.attribute.') => 'contact.attributes',
                $c['field'] === 'contact.tag' => 'contact.tags',
                $c['field'] === 'contact.segment' => 'contact.segment:'.strtolower(is_string($c['value'] ?? null) ? $c['value'] : ''),
                default => $c['field'],
            };
        }

        return array_values(array_unique($out));
    }

    private static function valueOk(string $kind, mixed $value): bool
    {
        return match ($kind) {
            'language' => in_array($value, ['ar', 'en'], true),
            'uuid' => is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1,
            'tier' => in_array($value, ['new', 'regular', 'vip'], true),
            'int' => is_int($value) && $value >= 0 && $value <= 1_000_000_000_00,
            'bool' => is_bool($value),
            'status' => in_array($value, self::ORDER_STATUSES, true),
            'payment' => in_array($value, ['cod', 'prepaid'], true),
            'reply_id' => is_string($value) && $value !== '' && mb_strlen($value) <= 256,
            default => false,
        };
    }
}
