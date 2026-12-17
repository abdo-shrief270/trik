<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Tenancy\TenantContext;
use InvalidArgumentException;
use Modules\Commerce\Application\AbandonedCarts;
use Modules\Inbox\Application\ConversationSegmentConditions;
use Modules\Orders\Application\CustomerSegmentConditions;
use Modules\Orders\Application\CustomerValueFilters;
use Modules\Risk\Application\CustomerRisk;

/**
 * Turns a valid segment definition (Domain\SegmentDefinition) into one SQL condition on `contacts_contacts c` and its
 * bindings. Safe by construction: every fragment is a constant chosen by the field and the operator (both from fixed
 * lists), every value a binding, custom field keys a binding too (`c.attributes ->> ?`). Fragments about other modules'
 * data come from their Application classes (orders: CustomerSegmentConditions, the inbox: ConversationSegmentConditions,
 * carts: AbandonedCarts), each in two forms (see CustomerSegmentConditions): `perRow: false` for counting the whole
 * workspace (one pass per set, hashed), `perRow: true` for a chunk of ids or one contact (indexed lookups per contact).
 */
final class SegmentCompiler
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ContactAttributes $attributes,
        private readonly CustomerSegmentConditions $orders,
        private readonly ConversationSegmentConditions $inbox,
        private readonly AbandonedCarts $carts,
        private readonly CustomerRisk $risk,
    ) {}

    /**
     * @param  array<string, mixed>  $definition  a valid definition
     * @return array{0: string, 1: list<mixed>}
     */
    public function compile(array $definition, bool $perRow = false): array
    {
        $types = array_map(fn (array $d): string => $d['type'], $this->attributes->byKey());

        return $this->group($definition, $perRow, $types);
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, string>  $types
     * @return array{0: string, 1: list<mixed>}
     */
    private function group(array $group, bool $perRow, array $types): array
    {
        $parts = [];
        foreach (is_array($group['rules'] ?? null) ? $group['rules'] : [] as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $parts[] = isset($rule['rules']) ? $this->group($rule, $perRow, $types) : $this->condition($rule, $perRow, $types);
        }
        if ($parts === []) {
            return ['true', []];
        }
        $glue = ($group['match'] ?? 'all') === 'any' ? ' or ' : ' and ';

        return ['('.implode($glue, array_column($parts, 0)).')', array_merge(...array_column($parts, 1))];
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, string>  $types
     * @return array{0: string, 1: list<mixed>}
     */
    private function condition(array $rule, bool $perRow, array $types): array
    {
        $field = (string) $rule['field'];
        $op = (string) $rule['op'];
        $value = $rule['value'] ?? null;
        $ws = $this->tenant->require();
        $since = 'now() - make_interval(days => ?)';

        if (str_starts_with($field, 'attribute.')) {
            return $this->attribute(substr($field, strlen('attribute.')), $op, $value, $types);
        }

        return match ($field) {
            'name', 'email' => $this->text("c.{$field}", $op, $value),
            'language' => match ($op) {
                'eq' => ['c.language = ?', [(string) $value]],
                'neq' => ['c.language is distinct from ?', [(string) $value]],
                'exists' => ['c.language is not null', []],
                default => ['c.language is null', []],
            },
            'created' => [$op === 'within_days' ? "c.created_at >= {$since}" : "c.created_at < {$since}", [(int) $value]],
            'blocked' => [$value === true ? 'c.blocked_at is not null' : 'c.blocked_at is null', []],
            'tag' => $this->inbox->tag($op === 'has', (string) $value, 'c.id', $perRow),
            'tier' => $this->tier($op, is_array($value) ? array_values(array_map('strval', $value)) : [], $perRow),
            'flag' => $this->flag($op === 'has', (string) $value, $perRow),
            'consent.marketing', 'consent.utility' => $this->consent(substr($field, strlen('consent.')), $op === 'is', (string) $value, $perRow, $ws),
            'orders.count', 'orders.delivered_count', 'orders.total_value', 'orders.delivered_value' => $this->orders->aggregate($field, $op, (int) $value, 'c.id', $perRow),
            'orders.last_order' => $this->orders->lastOrder($op, (int) $value, 'c.id', $perRow),
            'orders.product' => $this->orders->product($op, (string) $value, 'c.id', $perRow),
            'orders.governorate' => $this->orders->governorate($op, is_array($value) ? array_values(array_map('strval', $value)) : [], 'c.id', $perRow),
            'cart.abandoned' => $this->carts->segmentCondition((int) $value, 'c.phone', $ws),
            'engagement.last_message' => $this->inbox->lastMessage($op, is_int($value) ? $value : null, 'c.id', $perRow),
            default => throw new InvalidArgumentException("Unknown segment field {$field}."),
        };
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function text(string $column, string $op, mixed $value): array
    {
        // strpos, not like: a seller's % or _ is a character, never a pattern; folded like the inbox search
        $contains = "strpos(trik_search_normalize({$column}), trik_search_normalize(?)) > 0";

        return match ($op) {
            'contains' => [$contains, [(string) $value]],
            'not_contains' => ["not coalesce({$contains}, false)", [(string) $value]],
            'exists' => ["coalesce({$column}, '') <> ''", []],
            default => ["coalesce({$column}, '') = ''", []],
        };
    }

    /**
     * A custom field by its type in the workspace's schema: numbers compare as numbers (only values stored as JSON
     * numbers), dates as YYYY-MM-DD text, text and select folded (case aside). A key no longer in the schema compares
     * as text.
     *
     * @param  array<string, string>  $types
     * @return array{0: string, 1: list<mixed>}
     */
    private function attribute(string $key, string $op, mixed $value, array $types): array
    {
        $text = 'c.attributes ->> ?';
        if ($op === 'exists' || $op === 'not_exists') {
            return [$op === 'exists' ? "coalesce({$text}, '') <> ''" : "coalesce({$text}, '') = ''", [$key]];
        }
        $cmp = ['eq' => '=', 'neq' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op] ?? null;
        $type = $types[$key] ?? 'text';

        if ($type === 'number' && $cmp !== null) {
            $number = is_int($value) || is_float($value) ? $value : (is_numeric($value) ? (float) $value : null);
            if ($number === null) {
                return ['false', []];
            }

            return ["coalesce((case when jsonb_typeof(c.attributes -> ?) = 'number' then (c.attributes ->> ?)::numeric end) {$cmp} ?::numeric, false)", [$key, $key, (string) $number]];
        }
        if ($type === 'date' && $cmp !== null) {
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                return ['false', []];
            }

            return ["coalesce((case when ({$text}) ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' then ({$text}) end) collate \"C\" {$cmp} ? collate \"C\", false)", [$key, $key, $value]];
        }
        $folded = "lower({$text})";

        return match ($op) {
            'eq' => ["{$folded} = lower(?)", [$key, (string) $value]],
            'neq' => ["{$folded} is distinct from lower(?)", [$key, (string) $value]],
            'contains' => ["coalesce(strpos({$folded}, lower(?)) > 0, false)", [$key, (string) $value]],
            default => ['false', []], // a greater/less-than on a text field matches nothing
        };
    }

    /**
     * @param  list<string>  $tiers
     * @return array{0: string, 1: list<mixed>}
     */
    private function tier(string $op, array $tiers, bool $perRow): array
    {
        [$sql, $bindings] = $this->orders->tierIn($tiers, 'c.id', $perRow, (int) config('contacts.value.regular_orders', 2),
            (int) config('contacts.value.vip_orders', 5), (int) config('contacts.value.vip_value', 500_000));

        return [$op === 'in' ? $sql : "not {$sql}", $bindings];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function flag(bool $has, string $flag, bool $perRow): array
    {
        $conditions = [];
        if (in_array($flag, ['manual', 'any'], true)) {
            $conditions[] = ['c.flagged_at is not null', []];
        }
        if (in_array($flag, ['refusals', 'any'], true)) {
            $conditions[] = $this->orders->refusals('c.id', $perRow, (int) config('contacts.flags.refusals', 2),
                (float) config('contacts.flags.refusal_rate', 0.5), (int) config('contacts.flags.min_finished', 2));
        }
        $threshold = in_array($flag, ['high_risk_order', 'any'], true) ? $this->risk->threshold() : null;
        if ($threshold !== null) {
            $conditions[] = app(CustomerValueFilters::class)->riskyOpenOrder('c.id', $threshold);
        }
        $sql = $conditions === [] ? 'false' : '('.implode(' or ', array_column($conditions, 0)).')';
        $bindings = $conditions === [] ? [] : array_merge(...array_column($conditions, 1));

        return [$has ? $sql : "not {$sql}", $bindings];
    }

    /**
     * The latest consent entry for the purpose (ConsentRules' state): `none` when nothing is recorded.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function consent(string $purpose, bool $is, string $state, bool $perRow, string $ws): array
    {
        if ($perRow) {
            $latest = "(select k.status from contacts_consents k where k.workspace_id = ?::uuid and k.contact_id = c.id and k.channel = 'whatsapp' and k.purpose = ? order by k.id desc limit 1)";
            $sql = $state === 'none' ? "{$latest} is null" : "coalesce({$latest} = ?, false)";

            return [$is ? $sql : "not ({$sql})", $state === 'none' ? [$ws, $purpose] : [$ws, $purpose, $state]];
        }
        $latest = "select distinct on (k.contact_id) k.contact_id, k.status from contacts_consents k where k.workspace_id = ?::uuid and k.channel = 'whatsapp'"
            .' and k.purpose = ? order by k.contact_id, k.id desc';
        // `none`: not in the set of contacts with any entry; else in the set whose latest entry has this status
        $holds = $state === 'none'
            ? [CustomerValueFilters::once("c.id in (select s.contact_id from ({$latest}) s)", true), [$ws, $purpose]]
            : [CustomerValueFilters::once("c.id in (select s.contact_id from ({$latest}) s where s.status = ?)"), [$ws, $purpose, $state]];

        return [$is ? $holds[0] : "not ({$holds[0]})", $holds[1]];
    }
}
