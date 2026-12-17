<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Demo;

use Modules\Addresses\Domain\Governorate;

/**
 * Made-up Egyptian customers for factories and seeds (#93): Arabic or English names, mobile numbers in Trik's stored
 * form (2010…, 2011…, 2012…, 2015…), and addresses weighted towards where online orders come from. Built on DemoData:
 * nothing here is a real person; the numbers are random and nothing is ever sent to them (tests fake every provider,
 * the demo uses lab numbers).
 */
final class EgyptianFake
{
    public static function name(string $lang = 'ar'): string
    {
        return $lang === 'en'
            ? self::pick(DemoData::FIRST_EN).' '.self::pick(DemoData::LAST_EN)
            : self::pick(DemoData::FIRST_AR).' '.self::pick(DemoData::LAST_AR);
    }

    /** A mobile number as Trik stores it (country code, no +): 20 1[0125] and 8 digits. */
    public static function mobile(): string
    {
        return '201'.self::pick(['0', '1', '2', '5']).str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT);
    }

    /** The same number as a customer types it at checkout (01…). */
    public static function localMobile(): string
    {
        return '0'.substr(self::mobile(), 2);
    }

    public static function governorate(): Governorate
    {
        $total = array_sum(DemoData::GOVERNORATES);
        $roll = random_int(1, $total);
        foreach (DemoData::GOVERNORATES as $code => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return Governorate::from($code);
            }
        }

        return Governorate::Cairo;
    }

    /** @return array{raw: string, governorate: string, area: null, street: string, building: string, floor: string, apartment: string, landmark: string} */
    public static function address(string $lang = 'ar'): array
    {
        $street = $lang === 'en' ? self::pick(DemoData::STREETS_EN) : self::pick(DemoData::STREETS_AR);
        $landmark = $lang === 'en' ? self::pick(DemoData::LANDMARKS_EN) : self::pick(DemoData::LANDMARKS_AR);
        $building = (string) random_int(1, 120);
        $floor = (string) random_int(1, 12);
        $apartment = (string) random_int(1, 30);
        $governorate = self::governorate();

        return [
            'raw' => $lang === 'en' ? "{$building} {$street}, floor {$floor}, flat {$apartment}, {$landmark}" : "{$building} {$street}، الدور {$floor}، شقة {$apartment}، {$landmark}",
            'governorate' => $governorate->value,
            'area' => null,
            'street' => $street,
            'building' => $building,
            'floor' => $floor,
            'apartment' => $apartment,
            'landmark' => $landmark,
        ];
    }

    /** @return array{title: string, variant: string, price: int} a product line, price in piastres */
    public static function product(string $lang = 'ar'): array
    {
        [$title, $variants, $price] = self::pick(DemoData::PRODUCTS[$lang === 'en' ? 'en' : 'ar']);

        return ['title' => $title, 'variant' => self::pick($variants), 'price' => $price];
    }

    /**
     * @template T
     *
     * @param  array<array-key, T>  $items
     * @return T
     */
    private static function pick(array $items): mixed
    {
        return $items[array_rand($items)];
    }
}
