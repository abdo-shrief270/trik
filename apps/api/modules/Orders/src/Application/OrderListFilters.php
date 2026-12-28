<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Http\Problem;
use App\Support\Http\QueryFlag;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Profit\OrderProfits;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Domain\PaymentKind;
use Modules\Orders\Domain\PlacedWithin;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The orders list's filters (W5), shared by the list, its counts and its export (which stores them and applies them in
 * the queue): `status`, `contact_id`, `needs_address_fix`, `phone` (#91), `branch_id` (#291), `governorate` (OrderRegions),
 * `payment` (PaymentKind), `courier`, `source` (the store), `placed` (PlacedWithin), `placed_from` / `placed_to` (whole days of the workspace's time zone), `profit`
 * (`profitable` | `loss`, only where the reader may see profit) and `q`: the order number (with or without `#`), the
 * tracking number, the customer's name, or the start of their phone for people who see phones.
 */
final class OrderListFilters
{
    /** The filters the side panel counts, each under all the others (OrderCounts). */
    public const array FACETS = ['status', 'payment', 'courier', 'source', 'profit', 'governorate', 'branch_id'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ContactDirectory $contacts,
        private readonly OrderProfits $profits,
        private readonly WorkspaceLocale $locale,
    ) {}

    /**
     * @param  string  $prefix  where the filters are in a JSON body (`filters.`), for the rules that name another filter
     * @return array<string, mixed> validation rules, for a query string or (with $json) a JSON body
     */
    public static function rules(bool $json = false, string $prefix = ''): array
    {
        return [
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'contact_id' => ['sometimes', 'uuid'],
            'needs_address_fix' => $json ? ['sometimes', 'boolean'] : QueryFlag::rules(),
            'phone' => ['sometimes', 'string', 'max:40'],
            'branch_id' => ['sometimes', 'uuid'],
            'governorate' => OrderRegions::rules(),
            'payment' => ['sometimes', 'string', 'max:40', self::listOf(PaymentKind::values())],
            // the names on the orders themselves (a store's are free text, Arabic too), as GET /orders/counts lists them
            'courier' => ['sometimes', 'string', 'max:610', 'regex:/^[^,\p{C}]{1,60}(,[^,\p{C}]{1,60}){0,9}$/u'],
            'source' => ['sometimes', 'string', 'max:100', self::listOf(array_map(fn (OrderSource $s): string => $s->value, OrderSource::cases()))],
            'placed' => self::placedRules($prefix),
            'placed_from' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'placed_to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'profit' => ['sometimes', Rule::in(['profitable', 'loss'])],
            'q' => ['sometimes', 'string', 'min:2', 'max:100', 'regex:/^\P{Cc}+$/u'], // readable text: broken bytes are refused, not sent to the database
        ];
    }

    /**
     * The validated request as plain filters: what the person typed is resolved now, under their own permissions (the
     * phone search needs contacts.pii.view, the profit filter needs profit), so the export can apply them later.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalize(array $data): array
    {
        $text = fn (string $key): ?string => is_string($data[$key] ?? null) && trim($data[$key]) !== '' ? trim($data[$key]) : null;
        $filters = [];
        foreach (['status', 'contact_id', 'branch_id'] as $key) {
            if ($text($key) !== null) {
                $filters[$key] = $text($key);
            }
        }
        if (isset($filters['branch_id'])) {
            $filters['branch_id'] = strtolower($filters['branch_id']); // as the database writes it: the counts compare text
        }
        foreach (['governorate', 'payment', 'courier', 'source'] as $key) {
            if ($text($key) !== null) {
                $filters[$key] = array_values(array_unique(array_map('trim', explode(',', (string) $text($key)))));
            }
        }
        if (in_array($data['needs_address_fix'] ?? null, [true, 1, '1', 'true'], true)) {
            $filters['needs_address_fix'] = true;
        }
        if ($text('phone') !== null) {
            PersonalDataMask::guardPhoneSearch(); // #85: a prefix search would unmask the number digit by digit
            $filters['phone'] = PhoneNumber::searchPrefix($text('phone'), WorkspaceLocale::localCallingCode())
                ?? throw Problem::invalid(['phone' => ['Type at least 4 digits of the phone number.']]);
        }
        $timezone = $this->locale->timezone($this->tenant->require());
        if ($text('placed') !== null) {
            [$filters['placed_from'], $filters['placed_before']] = array_map(fn (CarbonImmutable $at): string => $at->toIso8601String(), self::placed((string) $text('placed'), $timezone));
        }
        if ($text('placed_from') !== null) {
            $filters['placed_from'] = CarbonImmutable::parse($text('placed_from'), $timezone)->startOfDay()->utc()->toIso8601String();
        }
        if ($text('placed_to') !== null) {
            $filters['placed_before'] = CarbonImmutable::parse($text('placed_to'), $timezone)->addDay()->startOfDay()->utc()->toIso8601String();
        }
        if ($text('profit') !== null) {
            if (! $this->profits->visible()) {
                throw Problem::forbidden('profit-not-visible', 'Filtering by profit needs the profit feature and permission to see finance.');
            }
            $filters['profit'] = $text('profit');
        }
        if ($text('q') !== null) {
            $q = (string) $text('q');
            $filters['q'] = [
                'text' => $q,
                'numbers' => [$q, str_starts_with($q, '#') ? substr($q, 1) : '#'.$q],
                // digits only, and only for people who see phones (#85): the others never learn that a number matched
                'phone' => preg_match('/^[\s\d٠-٩۰-۹+()\-]+$/u', $q) === 1 && PersonalDataMask::reveals()
                    ? PhoneNumber::searchPrefix($q, WorkspaceLocale::localCallingCode()) : null,
                'contacts' => $this->contacts->search($q, 200),
            ];
        }

        return $filters;
    }

    /**
     * @param  Builder<Order>  $query
     * @param  array<string, mixed>  $filters  normalized
     * @return Builder<Order>
     */
    public function apply(Builder $query, array $filters): Builder
    {
        foreach (['status', 'contact_id', 'branch_id'] as $column) {
            if (isset($filters[$column])) {
                $query->where('orders_orders.'.$column, $filters[$column]);
            }
        }
        if (isset($filters['needs_address_fix'])) {
            $query->where('address_needs_fix', true);
        }
        if (isset($filters['phone'])) {
            self::phoneStarts($query, (string) $filters['phone']);
        }
        foreach (['courier', 'source'] as $column) {
            if (isset($filters[$column])) {
                $query->whereIn($column, (array) $filters[$column]);
            }
        }
        if (isset($filters['governorate'])) {
            OrderRegions::apply($query, $filters['governorate']);
        }
        if (isset($filters['payment'])) {
            $query->where(function (Builder $q) use ($filters): void {
                foreach ((array) $filters['payment'] as $kind) {
                    $q->orWhere(fn (Builder $w): Builder => self::payment($w, PaymentKind::from((string) $kind)));
                }
            });
        }
        if (isset($filters['placed_from'])) {
            $query->where('placed_at', '>=', CarbonImmutable::parse((string) $filters['placed_from']));
        }
        if (isset($filters['placed_before'])) {
            $query->where('placed_at', '<', CarbonImmutable::parse((string) $filters['placed_before']));
        }
        if (isset($filters['profit'])) {
            $query->whereIn('id', $this->profits->orderIds($filters['profit'] === 'loss' ? 'loss' : 'profitable'));
        }
        if (is_array($filters['q'] ?? null)) {
            $q = $filters['q'];
            $query->where(function (Builder $w) use ($q): void {
                $w->whereIn('number', (array) $q['numbers'])->orWhere('tracking_number', $q['text']);
                if (is_string($q['phone'] ?? null)) {
                    $w->orWhere(fn (Builder $p): Builder => self::phoneStarts($p, $q['phone']));
                }
                if (($q['contacts'] ?? []) !== []) {
                    $w->orWhereIn('contact_id', (array) $q['contacts']);
                }
            });
        }

        return $query;
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private static function payment(Builder $query, PaymentKind $kind): Builder
    {
        return match ($kind) {
            PaymentKind::Prepaid => $query->where('payment_method', 'prepaid'),
            PaymentKind::Deposit => $query->where('payment_method', 'cod')->whereIn('deposit_status', ['requested', 'paid']),
            PaymentKind::Cod => $query->where('payment_method', 'cod')->where(fn (Builder $q) => $q->whereNull('deposit_status')->orWhere('deposit_status', 'waived')),
        };
    }

    /**
     * The start of the customer's stored digits (orders_orders_phone_idx); a whole number matches itself. A byte-wise
     * range, not `like`: row-level security keeps a non-leakproof `like` out of the index condition (every order of the
     * workspace would be read), the pattern operators are leakproof. Digits only, so `:` (the byte after `9`) closes it.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private static function phoneStarts(Builder $query, string $prefix): Builder
    {
        return $query->whereRaw('customer_phone ~>=~ ? and customer_phone ~<~ ?', [$prefix, $prefix.':']);
    }

    /**
     * `placed` stands instead of the two dates, never beside them.
     *
     * @return list<mixed>
     */
    public static function placedRules(string $prefix = ''): array
    {
        return ['sometimes', Rule::enum(PlacedWithin::class), "prohibits:{$prefix}placed_from,{$prefix}placed_to"];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} from its first moment to just before its end, in UTC */
    public static function placed(string $within, string $timezone): array
    {
        [$first, $last] = PlacedWithin::from($within)->daysAgo();
        $today = CarbonImmutable::now($timezone)->startOfDay();

        return [$today->subDays($first)->startOfDay()->utc(), $today->subDays($last - 1)->startOfDay()->utc()];
    }

    /** @param list<string> $allowed */
    private static function listOf(array $allowed): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($allowed): void {
            if (! is_string($value) || array_diff(explode(',', $value), $allowed) !== []) {
                $fail('Use values from: '.implode(', ', $allowed).' (comma-separated).');
            }
        };
    }
}
