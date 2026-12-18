<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\AddressConfidence;
use Modules\Addresses\Domain\ArabicText;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\District;
use Modules\Addresses\Domain\Governorate;
use Modules\Addresses\Domain\NormalisedAddress;
use Modules\Addresses\Domain\Place;
use Modules\Addresses\Domain\Region;

/**
 * Reads a free-text Egyptian address (#109): Arabic, English or Franco, Arabic-Indic digits, the usual abbreviations
 * ("ش" street, "ع" building, "م" city, "ب" block). Out come the structured fields (governorate, area, street, building,
 * floor, apartment, landmark; the raw text kept), the district it matched in the local data (#90, exact or misspelt)
 * and the confidence (#110). Pure and in memory: no query, no I/O.
 *
 * How: the text is split into tokens; markers ("شارع", "عمارة", "الدور", "شقة", "بجوار"…) take the words that follow;
 * the remaining words are matched, longest first, against governorate and district names and their spellings; what is
 * still left becomes the street (or the building number, when it is a lone number before it).
 *
 * A Gulf address (#296: the address's country, or the country passed to parse(), is SA, AE, KW, QA, BH or OM) is read
 * the same way against that country's regions and places (GulfPlaces) instead of Egypt's governorates and districts;
 * the country names and Gulf address words (block, zone, avenue) are not taken for a street.
 */
final class AddressNormaliser
{
    public const VERSION = 'n1';

    private const STREET = ['شارع', 'ش', 'شوارع', 'street', 'st', 'str', 'share3', 'sharia', 'shar3', 'shareh', 'طريق', 'road', 'rd', 'ميدان', 'midan', 'square', 'sq', 'حاره', 'hara', 'عطفه', 'atfet', 'زقاق', 'ممر', 'محور', 'كورنيش', 'corniche', 'kornish'];

    private const BUILDING = ['عماره', 'ع', 'برج', 'مبني', 'عقار', 'منزل', 'بيت', 'فيلا', 'villa', 'building', 'bldg', 'bld', 'omara', '3omara', 'emara', 'imara', 'بلوك', 'block', 'blk', 'house', 'tower', 'b', 'ب'];

    private const FLOOR = ['دور', 'طابق', 'floor', 'flr', 'fl', 'dor', 'door', 'ط'];

    private const APARTMENT = ['شقه', 'apt', 'apartment', 'flat', 'sha2a', 'shaa', 'shaqa', 'shaka'];

    private const LANDMARK = ['بجوار', 'بجانب', 'جنب', 'جمب', 'امام', 'قدام', 'قصاد', 'مقابل', 'خلف', 'ورا', 'وراء', 'بعد', 'قبل', 'عند', 'ناصيه', 'قرب', 'بالقرب', 'اعلي', 'فوق', 'تحت', 'near', 'next', 'beside', 'behind', 'opposite', 'front', 'facing', 'gamb', 'ganb', 'odam', '2odam', 'oddam', 'wara', 'ba3d', 'b3d', 'abl', 'besides'];

    /** Words that say nothing about where: the country, "محافظة", "رقم" after a marker. */
    private const NOISE = ['مصر', 'egypt', 'eg', 'جمع', 'محافظه', 'governorate', 'gov', 'mohafza', 'mohafzet', 'العنوان', 'عنوان', 'address', 'تابع', 'التابع'];

    /** Gulf words that say nothing about where (the country names, "region", "emirate"), as keys (#296). */
    private const GULF_NOISE = ['السعوديه', 'المملكه', 'saudi', 'ksa', 'الامارات', 'امارات', 'uae', 'emirates', 'الكويت', 'kuwait', 'قطر', 'qatar',
        'البحرين', 'bahrain', 'عمان', 'oman', 'sultanate', 'سلطنه', 'emirate', 'اماره', 'region', 'municipality', 'بلديه', 'ولايه', 'wilayat'];

    /** Prefixes of place names that may be left out ("مدينة نصر" / "نصر" is not, but "مركز طوخ" / "طوخ" is). */
    private const PLACE_PREFIX = ['مدينه', 'حي', 'مركز', 'قسم', 'منطقه', 'قريه', 'عزبه', 'markaz', 'hay', 'city', 'madinet', 'madinat', 'district', 'qism', 'kism', 'منطقة'];

    private const ORDINALS = [
        'اول' => '1', 'اولي' => '1', 'ثاني' => '2', 'تاني' => '2', 'ثالث' => '3', 'تالت' => '3', 'رابع' => '4', 'خامس' => '5',
        'سادس' => '6', 'سابع' => '7', 'ثامن' => '8', 'تامن' => '8', 'تاسع' => '9', 'عاشر' => '10', 'ارضي' => 'أرضي', 'ارضى' => 'أرضي',
        'first' => '1', 'second' => '2', 'third' => '3', 'fourth' => '4', 'fifth' => '5', 'sixth' => '6', 'ground' => 'أرضي',
        '1st' => '1', '2nd' => '2', '3rd' => '3', '4th' => '4', '5th' => '5', '6th' => '6', '7th' => '7', '8th' => '8', '9th' => '9', '10th' => '10',
    ];

    private const SEPARATORS = [',', ';', '(', ')', '[', ']', '|'];

    public function __construct(private readonly Districts $districts, private readonly GulfPlaces $gulf = new GulfPlaces) {}

    /** The confidence below which an address needs a fix (config trik.addresses.low_confidence, default 60). */
    public static function lowBelow(): int
    {
        return max(1, min(100, (int) config('trik.addresses.low_confidence', AddressConfidence::LOW)));
    }

    /**
     * An order's address: the structured fields given (by the store or an agent) win, the raw text fills the rest.
     *
     * @param  array{latitude: float, longitude: float, name: string|null, address: string|null}|null  $location
     */
    public function normalise(Address $input, bool $hasPhone = false, ?array $location = null): NormalisedAddress
    {
        $text = implode(' , ', array_filter([$input->raw, $input->area, $input->street, $input->landmark], fn (?string $s): bool => $s !== null && trim($s) !== ''));

        return $this->read($text, $input, $hasPhone, $location);
    }

    /**
     * Free text as typed (a customer's reply, a pasted address), with a governorate already known if any. With a Gulf
     * $country (#296: the customer's phone country), the text is read against that country's regions and places, and
     * $region (a code of that country) is the region already known.
     */
    public function parse(string $text, ?Governorate $governorate = null, bool $hasPhone = false, ?Country $country = null, ?string $region = null): NormalisedAddress
    {
        $text = mb_substr(trim($text), 0, 500);
        $given = GulfPlaces::isGulf($country) && $country !== null
            ? new Address(raw: $text === '' ? null : $text, country: $country->value, region: $region !== null && Country::ofRegion($region) === $country ? $region : null)
            : new Address(raw: $text === '' ? null : $text, governorate: $governorate);

        return $this->read($text, $given, $hasPhone, null);
    }

    /** @param array{latitude: float, longitude: float, name: string|null, address: string|null}|null $location */
    private function read(string $text, Address $given, bool $hasPhone, ?array $location): NormalisedAddress
    {
        $country = Country::tryFrom($given->countryCode());
        $gulf = GulfPlaces::isGulf($country) && $country !== null ? $country : null;
        $gulfNoise = $gulf === null ? [] : array_map(ArabicText::key(...), self::GULF_NOISE);
        $tokens = ArabicText::tokens($text);
        $keys = array_map(ArabicText::key(...), $tokens);
        $n = count($tokens);
        $used = self::nothingUsed($n);
        $sep = array_map(fn (string $t): bool => in_array($t, self::SEPARATORS, true), $tokens);
        foreach ($keys as $i => $key) { // "م نصر" = "مدينة نصر"
            if ($key === 'م' && isset($keys[$i + 1]) && preg_match('/^\p{L}/u', $keys[$i + 1]) === 1) {
                $keys[$i] = 'مدينه';
            }
        }
        $street = $building = $floor = $apartment = null;
        $landmarks = [];

        $isNumber = fn (int $i): bool => $i < $n && preg_match('/^\d{1,5}(?:[\/\-]?\d{1,4})?\p{L}?$/u', $tokens[$i]) === 1;
        $isMarker = fn (int $i): bool => $i < $n && $this->markerOf($keys[$i]) !== null;
        $free = function (int $i) use (&$used, $sep, $n): bool { // by reference: the passes mark words as they go
            return $i < $n && ! $used[$i] && ! $sep[$i];
        };

        // Pass A: markers take the words that follow them.
        for ($i = 0; $i < $n; $i++) {
            if ($used[$i] || $sep[$i]) {
                continue;
            }
            $marker = $this->markerOf($keys[$i]);
            // "ش" and "ب" are ambiguous: "ش 5" after a floor is an apartment, "ب" means a block only before a number
            if ($keys[$i] === 'ش' && $isNumber($i + 1) && ($floor !== null || $building !== null) && $apartment === null) {
                $marker = 'apartment';
            }
            if (in_array($keys[$i], ['b', 'ب'], true) && ! $isNumber($i + 1)) {
                $marker = null;
            }
            if ($marker === null || $this->startsPlace($keys, $i, $sep, $gulf)) {
                continue; // "برج العرب" is a city, not a tower
            }
            $j = $i + 1;
            if ($j < $n && in_array($keys[$j], ['رقم', 'no', 'number', 'num'], true)) {
                $used[$j] = true;
                $j++;
            }

            if ($marker === 'floor' || $marker === 'apartment') {
                $value = $j < $n ? (self::ORDINALS[$keys[$j]] ?? ($isNumber($j) ? $tokens[$j] : null)) : null;
                if ($value === null) {
                    continue; // "الدور" alone, or "شقة" with no number: not a part we can use
                }
                $used[$i] = $used[$j] = true;
                if ($marker === 'floor') {
                    $floor ??= $value;
                } else {
                    $apartment ??= $value;
                }

                continue;
            }

            if ($marker === 'building') {
                $used[$i] = true;
                if ($isNumber($j)) {
                    $used[$j] = true;
                    $building ??= $tokens[$j];
                } elseif (in_array($keys[$i], ['برج', 'فيلا', 'villa', 'tower'], true)) {
                    $name = [];
                    for (; $free($j) && ! $isMarker($j) && count($name) < 3; $j++) {
                        $name[] = $tokens[$j];
                        $used[$j] = true;
                    }
                    $building ??= trim($tokens[$i].' '.implode(' ', $name));
                }

                continue;
            }

            if ($marker === 'street') {
                // "12 شارع التحرير": the number before the street is the building
                if ($i > 0 && ! $used[$i - 1] && ! $sep[$i - 1] && $isNumber($i - 1) && $building === null) {
                    $building = $tokens[$i - 1];
                    $used[$i - 1] = true;
                }
                $used[$i] = true;
                $words = [];
                for (; $free($j) && (! $isMarker($j) || ($words === [] && $this->markerOf($keys[$j]) === 'street')); $j++) {
                    if ($words !== [] && $this->startsPlace($keys, $j, $sep, $gulf)) {
                        break; // "ش 9 المقطم": the district is not part of the street
                    }
                    if ($words !== [] && $isNumber($j) && ! $isNumber($j - 1)) {
                        $building ??= $tokens[$j]; // "شارع التحرير 12"
                        $used[$j] = true;
                        $j++;

                        break;
                    }
                    $words[] = $tokens[$j];
                    $used[$j] = true;
                }
                if ($words === [] && in_array($keys[$i], ['st', 'str', 'street', 'road', 'rd', 'sq', 'square'], true)) {
                    // "Mostafa El Nahas St": the marker after the name (English only)
                    for ($k = $i - 1; $k >= 0 && ! $used[$k] && ! $sep[$k]; $k--) {
                        array_unshift($words, $tokens[$k]);
                        $used[$k] = true;
                    }
                    if (count($words) > 1 && $isNumber($k + 1) && $building === null) {
                        $building = array_shift($words);
                    }
                    if ($words !== []) {
                        $street ??= implode(' ', $words).' '.$tokens[$i];
                    }
                } elseif ($words !== []) {
                    $plain = in_array($keys[$i], ['ش', 'شارع', 'st', 'str', 'street', 'share3', 'sharia', 'shar3', 'shareh', 'شوارع'], true);
                    $arabic = preg_match('/\p{Arabic}/u', $tokens[$i].implode('', $words)) === 1;
                    $street ??= match (true) {
                        $plain && $arabic => 'شارع '.implode(' ', $words),
                        $plain && ctype_digit($words[0]) => 'Street '.implode(' ', $words),
                        $plain => implode(' ', $words).' St',
                        default => $tokens[$i].' '.implode(' ', $words),
                    };
                }

                continue;
            }

            // landmark: up to the end of the part
            $words = [$tokens[$i]];
            $used[$i] = true;
            for (; $free($j) && ! in_array($this->markerOf($keys[$j]), ['floor', 'apartment', 'building'], true); $j++) {
                $words[] = $tokens[$j];
                $used[$j] = true;
            }
            if (count($words) > 1) {
                $landmarks[] = implode(' ', $words);
            }
        }

        // Pass B: governorates and districts (a Gulf country's regions and places), longest name first.
        $govText = null;
        $regText = null;
        $placeKeys = [];
        for ($i = 0; $i < $n; $i++) {
            if (! $free($i)) {
                continue;
            }
            if ((in_array($keys[$i], self::NOISE, true) || in_array($keys[$i], $gulfNoise, true)) && ! $this->startsPlace($keys, $i, $sep, $gulf)) {
                $used[$i] = true;

                continue;
            }
            for ($len = min(5, $n - $i); $len >= 1; $len--) {
                $window = range($i, $i + $len - 1);
                if (array_filter($window, fn (int $k): bool => ! $free($k)) !== []) {
                    continue;
                }
                $key = self::join($keys, $window);
                $short = $len > 1 && in_array($keys[$i], self::PLACE_PREFIX, true) ? self::join($keys, array_slice($window, 1)) : null;
                if ($gulf !== null) {
                    $reg = $this->gulf->regionByKey($gulf, $key) ?? ($short === null ? null : $this->gulf->regionByKey($gulf, $short));
                    $hit = $reg !== null || $this->gulf->placesByKey($gulf, $key) !== [] || ($short !== null && $this->gulf->placesByKey($gulf, $short) !== []);
                    if (! $hit || ($len === 1 && mb_strlen($key) < 3 && $reg === null && ! str_starts_with($tokens[$i], 'ال'))) {
                        continue;
                    }
                    foreach ($window as $k) {
                        $used[$k] = true;
                    }
                    if ($reg !== null) {
                        $regText ??= $reg;
                    } else {
                        $placeKeys[] = $this->gulf->placesByKey($gulf, $key) !== [] ? $key : (string) $short;
                    }
                    $i += $len - 1;

                    break;
                }
                $gov = $this->districts->governorateByKey($key) ?? ($short === null ? null : $this->districts->governorateByKey($short));
                $hit = $gov !== null || $this->districts->byKey($key) !== [] || ($short !== null && $this->districts->byKey($short) !== []);
                // a two-letter name only as written with its article ("الصف"), never a bare word
                if (! $hit || ($len === 1 && mb_strlen($key) < 3 && $gov === null && ! str_starts_with($tokens[$i], 'ال'))) {
                    continue;
                }
                foreach ($window as $k) {
                    $used[$k] = true;
                }
                if ($gov !== null) {
                    $govText ??= $gov;
                } else {
                    $placeKeys[] = $this->districts->byKey($key) !== [] ? $key : (string) $short;
                }
                $i += $len - 1;

                break;
            }
        }

        $place = null;
        $regionCode = null;
        if ($gulf !== null) {
            // Which region, which place (#296), then a misspelt name: the Egyptian rules below, on the Gulf data.
            $regionCode = $given->region ?? $regText?->code;
            $source = $given->region !== null ? 'structured' : ($regText !== null ? 'text' : null);
            $fuzzy = $conflict = false;
            $conflictName = null;
            foreach ($placeKeys as $key) {
                $candidates = $this->gulf->placesByKey($gulf, $key);
                $inRegion = $regionCode === null ? $candidates : array_values(array_filter($candidates, fn (Place $p): bool => $p->region === $regionCode));
                if ($inRegion !== []) {
                    $place = $inRegion[0];

                    break;
                }
                $conflict = true;
                $conflictName ??= $candidates[0]->nameAr;
            }
            for ($i = 0; $i < $n && ($place === null || $regionCode === null); $i++) {
                foreach ([2, 1] as $len) {
                    if (! $free($i) || ($len === 2 && ! $free($i + 1)) || $isNumber($i)) {
                        continue;
                    }
                    $key = $len === 2 ? $keys[$i].$keys[$i + 1] : $keys[$i];
                    $match = $this->gulf->closest($gulf, $key, $regionCode);
                    if ($match instanceof Region && $regionCode === null) {
                        $regionCode = $match->code;
                        $source = 'text';
                    } elseif ($match instanceof Place && $place === null && ($regionCode === null || $match->region === $regionCode)) {
                        $place = $match;
                        $fuzzy = true;
                    } else {
                        continue;
                    }
                    for ($k = $i; $k < $i + $len; $k++) {
                        $used[$k] = true;
                    }

                    break;
                }
            }
            if ($regionCode === null && $place !== null) {
                $regionCode = $place->region;
                $source = 'district';
            }
            $governorate = null;
            $district = null;
        } else {
            // Which governorate, which district.
            $governorate = $given->governorate ?? $govText;
            $source = $given->governorate !== null ? 'structured' : ($govText !== null ? 'text' : null);
            $district = null;
            $fuzzy = false;
            $conflict = false;
            $conflictName = null;
            foreach ($placeKeys as $key) {
                $candidates = $this->districts->byKey($key);
                $inGov = $governorate === null ? $candidates : array_values(array_filter($candidates, fn (District $d): bool => $d->governorate === $governorate));
                if ($inGov !== []) {
                    $district = $inGov[0];

                    break;
                }
                $conflict = true;
                $conflictName ??= $candidates[0]->nameAr;
            }

            // Pass C: a misspelt name ("el ma3adi", "المعادى", "zamalik"), only when nothing matched exactly.
            if ($district === null || $governorate === null) {
                for ($i = 0; $i < $n && ($district === null || $governorate === null); $i++) {
                    foreach ([2, 1] as $len) {
                        if (! $free($i) || ($len === 2 && ! $free($i + 1)) || $isNumber($i)) {
                            continue;
                        }
                        $key = $len === 2 ? $keys[$i].$keys[$i + 1] : $keys[$i];
                        $match = $this->districts->closest($key, $governorate);
                        if ($match instanceof Governorate && $governorate === null) {
                            $governorate = $match;
                            $source = 'text';
                        } elseif ($match instanceof District && $district === null && ($governorate === null || $match->governorate === $governorate)) {
                            $district = $match;
                            $fuzzy = true;
                        } else {
                            continue;
                        }
                        for ($k = $i; $k < $i + $len; $k++) {
                            $used[$k] = true;
                        }

                        break;
                    }
                }
            }

            if ($governorate === null && $district !== null) {
                $governorate = $district->governorate;
                $source = 'district';
            }
        }

        // What is left: the first part with words is the street (a lone number before it, the building).
        $parts = [];
        $part = [];
        for ($i = 0; $i <= $n; $i++) {
            if ($i === $n || $sep[$i] || $used[$i]) {
                if ($part !== []) {
                    $parts[] = $part;
                }
                $part = [];

                continue;
            }
            $part[] = $i;
        }
        foreach ($parts as $part) {
            $words = array_values(array_filter($part, fn (int $k): bool => ! preg_match('/^\+?\d{8,}$/', $tokens[$k]))); // a phone number in the address
            if ($words === []) {
                continue;
            }
            if ($building === null && count($words) > 1 && $isNumber($words[0])) {
                $building = $tokens[$words[0]];
                array_shift($words);
            }
            $hasLetters = array_filter($words, fn (int $k): bool => preg_match('/\p{L}/u', $tokens[$k]) === 1) !== [];
            if ($street === null && $hasLetters) {
                $street = implode(' ', array_map(fn (int $k): string => $tokens[$k], $words));
            } elseif ($building === null && count($words) === 1 && $isNumber($words[0])) {
                $building = $tokens[$words[0]];
            }
        }

        $area = $given->area ?? $district->nameAr ?? $place->nameAr ?? $conflictName;
        $address = new Address(
            raw: $given->raw ?? ($text === '' ? null : mb_substr($text, 0, 500)),
            governorate: $governorate,
            country: $gulf?->value,
            region: $gulf === null ? null : $regionCode,
            area: self::cut($area, 120),
            street: self::cut($given->street ?? $street, 200),
            building: self::cut($given->building ?? $building, 40),
            floor: self::cut($given->floor ?? $floor, 20),
            apartment: self::cut($given->apartment ?? $apartment, 20),
            landmark: self::cut($given->landmark ?? ($landmarks === [] ? null : implode('، ', $landmarks)), 200),
        );

        $codes = [];
        if ($source === 'structured' || $source === 'text') {
            $codes[] = 'governorate_matched';
        } elseif ($source === 'district') {
            $codes[] = 'governorate_from_district';
        }
        if ($conflict && $district === null) {
            $codes[] = 'governorate_conflict';
        }
        if ($district !== null || $place !== null) {
            $codes[] = $fuzzy ? 'district_fuzzy' : 'district_matched';
        } elseif ($address->area !== null) {
            $codes[] = 'area_unknown';
        }
        foreach (['street_present' => $address->street, 'building_number' => $address->building, 'landmark' => $address->landmark] as $code => $value) {
            if ($value !== null) {
                $codes[] = $code;
            }
        }
        if ($address->floor !== null || $address->apartment !== null) {
            $codes[] = 'floor_or_apartment';
        }
        if ($hasPhone) {
            $codes[] = 'phone_present';
        }
        if ($location !== null) {
            $codes[] = 'location_pin';
        }

        $version = self::VERSION.'/'.($gulf === null ? $this->districts->version() : $gulf->value.'-'.$this->gulf->version($gulf));

        return new NormalisedAddress($address, $district, $source, AddressConfidence::of($codes), $version, $location, $place);
    }

    /** @return 'street'|'building'|'floor'|'apartment'|'landmark'|null */
    private function markerOf(string $key): ?string
    {
        return match (true) {
            in_array($key, self::STREET, true) => 'street',
            in_array($key, self::BUILDING, true) => 'building',
            in_array($key, self::FLOOR, true) => 'floor',
            in_array($key, self::APARTMENT, true) => 'apartment',
            in_array($key, self::LANDMARK, true) => 'landmark',
            default => null,
        };
    }

    /**
     * @param  list<string>  $keys
     * @param  list<bool>  $sep
     */
    private function startsPlace(array $keys, int $i, array $sep, ?Country $gulf = null): bool
    {
        $key = '';
        for ($k = $i; $k < min(count($keys), $i + 4) && ! $sep[$k]; $k++) {
            $key .= $keys[$k];
            if (mb_strlen($key) >= 3 && ($gulf === null ? $this->districts->isPlaceKey($key) : $this->gulf->isPlaceKey($gulf, $key))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The phrase key of a window of tokens, articles ("el", "al") left out as phraseKey() does.
     *
     * @param  list<string>  $keys
     * @param  list<int>  $window
     */
    private static function join(array $keys, array $window): string
    {
        $out = '';
        foreach ($window as $k) {
            if ($keys[$k] !== 'el' && $keys[$k] !== 'al') {
                $out .= $keys[$k];
            }
        }

        return $out;
    }

    private static function cut(?string $value, int $max): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === null || $value === '' ? null : mb_substr($value, 0, $max);
    }

    /**
     * Which tokens a pass has taken; the passes share it by reference.
     *
     * @return array<int, bool>
     */
    private static function nothingUsed(int $n): array
    {
        return $n === 0 ? [] : array_fill(0, $n, false);
    }
}
