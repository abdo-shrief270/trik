<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Privacy\PersonalDataMask;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Orders for the command bar (M5), in the active workspace, newest first, each lookup on an index: the number typed as
 * it is or with its `#` (orders_orders_number_idx, exact), the customer's phone prefix for people who see phones
 * (orders_orders_phone_idx; #85: never for masked phones), and the orders of customers the search already found
 * (orders_orders_contact_idx).
 */
final class OrderSearch
{
    /**
     * @param  list<string>  $contactIds  customers matched by name (Contacts' search)
     * @return list<OrderSnapshot>
     */
    public function find(string $text, array $contactIds, int $limit): array
    {
        $text = trim($text);
        $numbers = array_values(array_unique(array_filter([$text, str_starts_with($text, '#') ? substr($text, 1) : '#'.$text], fn (string $n): bool => $n !== '' && mb_strlen($n) <= 64)));
        $found = Order::query()->whereIn('number', $numbers)->orderByDesc('placed_at')->limit($limit)->get()->all();

        $prefix = preg_match('/^[\s\d٠-٩۰-۹+()\-]+$/u', $text) === 1 && PersonalDataMask::reveals()
            ? PhoneNumber::searchPrefix($text, WorkspaceLocale::localCallingCode())
            : null;
        if ($prefix !== null && count($found) < $limit) {
            array_push($found, ...Order::query()->whereRaw('customer_phone ~>=~ ? and customer_phone ~<~ ?', [$prefix, $prefix.':'])
                ->orderByDesc('placed_at')->limit($limit)->get()->all());
        }
        if ($contactIds !== [] && count($found) < $limit) {
            array_push($found, ...Order::query()->whereIn('contact_id', array_slice($contactIds, 0, 50))->orderByDesc('placed_at')->limit($limit)->get()->all());
        }
        $out = [];
        foreach ($found as $o) {
            $out[$o->id] ??= OrderReader::snapshotOf($o);
        }

        return array_slice(array_values($out), 0, $limit);
    }
}
