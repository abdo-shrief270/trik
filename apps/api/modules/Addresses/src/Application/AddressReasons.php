<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

/** Confidence reasons (#110) in Arabic and English, for the API (clients may also translate the codes themselves). */
final class AddressReasons
{
    private const TEXT = [
        'governorate_matched' => ['ar' => 'المحافظة معروفة', 'en' => 'The governorate is known'],
        'governorate_from_district' => ['ar' => 'المحافظة مفهومة من المنطقة', 'en' => 'The governorate follows from the area'],
        'governorate_conflict' => ['ar' => 'المنطقة مش في المحافظة المكتوبة', 'en' => 'The area is not in the governorate given'],
        'district_matched' => ['ar' => 'المنطقة معروفة', 'en' => 'The area is a known one'],
        'district_fuzzy' => ['ar' => 'المنطقة معروفة بس مكتوبة غلط', 'en' => 'The area is known, but misspelt'],
        'area_unknown' => ['ar' => 'منطقة مش في قائمتنا', 'en' => 'An area we do not know'],
        'street_present' => ['ar' => 'فيه اسم شارع', 'en' => 'A street is given'],
        'building_number' => ['ar' => 'فيه رقم عمارة', 'en' => 'A building number is given'],
        'landmark' => ['ar' => 'فيه علامة مميزة', 'en' => 'A landmark is given'],
        'floor_or_apartment' => ['ar' => 'فيه الدور أو الشقة', 'en' => 'The floor or flat is given'],
        'phone_present' => ['ar' => 'رقم موبايل للتوصيل', 'en' => 'A phone number for the courier'],
        'location_pin' => ['ar' => 'العميل بعت اللوكيشن', 'en' => 'The customer sent a location pin'],
    ];

    /**
     * @param  list<array{code: string, points: int}>  $reasons
     * @return list<array{code: string, points: int, ar: string, en: string}>
     */
    public static function explain(array $reasons): array
    {
        return array_map(fn (array $r): array => [...$r, ...(self::TEXT[$r['code']] ?? ['ar' => $r['code'], 'en' => $r['code']])], $reasons);
    }
}
