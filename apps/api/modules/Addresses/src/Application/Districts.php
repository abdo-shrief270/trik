<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Modules\Addresses\Domain\ArabicText;
use Modules\Addresses\Domain\District;
use Modules\Addresses\Domain\Governorate;

/**
 * The local address data (#90), read from the module's data file (data/<country>.php) and indexed in memory once per
 * worker: it never changes while the process runs (a new dataset ships with a release), so keeping it is Octane-safe.
 * The same rows are in `addresses_districts` (DistrictSeed) for SQL and the search endpoint.
 */
final class Districts
{
    public const COUNTRY = 'EG';

    /** Governorate spellings beyond the official names (phrase keys are built from these). */
    private const GOVERNORATE_SPELLINGS = [
        'C' => ['kahira', 'qahira', 'el kahera', 'cairo', 'القاهره الكبري', 'kairo'],
        'GZ' => ['gizeh', 'geeza', 'jiza', 'el giza', 'giza'],
        'ALX' => ['alex', 'alexandria', 'eskendereya', 'iskandariya', 'eskendria', 'اسكندريه', 'الاسكندريه', 'alexandrie'],
        'KB' => ['qalyoubia', 'kalyubia', 'qaliubiya', 'qalubia', 'kalioubia', 'qalyubiya', 'القليوبيه'],
        'SHR' => ['sharkia', 'sharkiya', 'sharqiya', 'sharkeya', 'el sharkia', 'el sharqia'],
        'DK' => ['dakahleya', 'daqahlia', 'dakahlya', 'dakhalia', 'dakahlia', 'el dakahlia'],
        'GH' => ['gharbiya', 'gharbeya', 'el gharbia'],
        'MNF' => ['menoufia', 'menofia', 'minufiya', 'menoufeya', 'monofia', 'el menofia'],
        'BH' => ['behera', 'buhayrah', 'beheirah', 'el beheira', 'el behira'],
        'KFS' => ['kafr el sheikh', 'kafrelsheikh', 'kafr sheikh', 'kafr el shiekh'],
        'DT' => ['domyat', 'dumyat', 'damietta', 'dumiat'],
        'PTS' => ['port said', 'portsaid', 'borsaid', 'بور سعيد'],
        'IS' => ['ismailiya', 'ismaileya', 'ismailia', 'esmailia', 'الاسماعيليه'],
        'SUZ' => ['suweis', 'el suez', 'suez'],
        'FYM' => ['fayoum', 'fayum', 'el fayoum', 'faiyum'],
        'BNS' => ['bani suef', 'bani sweif', 'beni sweif', 'beni suef', 'بنى سويف'],
        'MN' => ['menia', 'minia', 'el minya', 'minya'],
        'AST' => ['assiut', 'assuit', 'asiut', 'asyut', 'assyut'],
        'SHG' => ['suhag', 'souhag', 'sohag'],
        'KN' => ['kena', 'qina', 'qena'],
        'LX' => ['uqsur', 'luxor', 'el luxor'],
        'ASN' => ['aswaan', 'aswan'],
        'BA' => ['red sea', 'bahr ahmar', 'el bahr el ahmar'],
        'WAD' => ['new valley', 'wadi gedid', 'wadi jadid', 'el wadi el gedid'],
        'MT' => ['matruh', 'marsa matrouh', 'marsa matruh', 'matrouh', 'مرسي مطروح'],
        'SIN' => ['north sinai', 'shamal sina', 'شمال سينا'],
        'JS' => ['south sinai', 'ganoub sina', 'جنوب سينا'],
    ];

    /** @var array{version: string, all: list<District>, byCode: array<string, District>, byKey: array<string, list<District>>, governorates: array<string, Governorate>, byGovernorate: array<string, list<District>>, fuzzy: array<string, string>}|null */
    private static ?array $index = null;

    public function version(): string
    {
        return self::index()['version'];
    }

    /** @return list<District> */
    public function all(): array
    {
        return self::index()['all'];
    }

    public function byCode(string $code): ?District
    {
        return self::index()['byCode'][$code] ?? null;
    }

    /** @return list<District> sorted by Arabic name */
    public function forGovernorate(Governorate $governorate): array
    {
        return self::index()['byGovernorate'][$governorate->value] ?? [];
    }

    /** @return list<District> the districts a phrase key names (several when the name is ambiguous), dataset order */
    public function byKey(string $key): array
    {
        return self::index()['byKey'][$key] ?? [];
    }

    public function governorateByKey(string $key): ?Governorate
    {
        return self::index()['governorates'][$key] ?? null;
    }

    /** True when some district or governorate name starts with this key (used to stop a street name before a place). */
    public function isPlaceKey(string $key): bool
    {
        $i = self::index();

        return isset($i['byKey'][$key]) || isset($i['governorates'][$key]);
    }

    /**
     * Fuzzy match of a misspelt name (edit distance on a one-byte-per-letter form): the closest district, or
     * governorate, when it is unambiguous and close enough for the name's length.
     */
    public function closest(string $key, ?Governorate $within = null): District|Governorate|null
    {
        $len = mb_strlen($key);
        if ($len < 4) {
            return null;
        }
        $limit = $len >= 9 ? 2 : 1;
        $ascii = ArabicText::ascii($key);
        $i = self::index();
        $best = null;
        $bestDistance = PHP_INT_MAX;
        $tie = false;

        foreach ($i['fuzzy'] as $candidate => $original) {
            if (abs(strlen($candidate) - strlen($ascii)) > $limit) {
                continue;
            }
            $d = levenshtein($ascii, $candidate);
            if ($d > $limit || $d > $bestDistance) {
                continue;
            }
            $target = $i['governorates'][$original] ?? null;
            if ($target === null) {
                $districts = $i['byKey'][$original];
                if ($within !== null) {
                    $districts = array_values(array_filter($districts, fn (District $x): bool => $x->governorate === $within));
                }
                $target = $districts[0] ?? null;
            }
            if ($target === null) {
                continue;
            }
            $tie = $d === $bestDistance && $best !== $target;
            if ($d < $bestDistance) {
                $tie = false;
            }
            $best = $target;
            $bestDistance = $d;
        }

        return $tie || $bestDistance === 0 ? null : $best;
    }

    /** @return array{version: string, all: list<District>, byCode: array<string, District>, byKey: array<string, list<District>>, governorates: array<string, Governorate>, byGovernorate: array<string, list<District>>, fuzzy: array<string, string>} */
    private static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        /** @var array{country: string, version: string, districts: list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: list<string>}>} $data */
        $data = require dirname(__DIR__, 2).'/data/'.strtolower(self::COUNTRY).'.php';
        $all = $byCode = $byKey = $byGovernorate = $governorates = $fuzzy = [];

        foreach (Governorate::cases() as $g) {
            foreach ([$g->nameAr(), $g->nameEn(), ...self::GOVERNORATE_SPELLINGS[$g->value]] as $name) {
                $key = ArabicText::phraseKey($name);
                if ($key !== '') {
                    $governorates[$key] = $g;
                    $fuzzy[ArabicText::ascii($key)] = $key;
                }
            }
        }

        foreach ($data['districts'] as [$gov, $slug, $kind, $ar, $en, $aliases]) {
            $district = new District($data['country'], "{$gov}.{$slug}", Governorate::from($gov), $kind, $ar, $en, $aliases);
            $all[] = $district;
            $byCode[$district->code] = $district;
            $byGovernorate[$gov][] = $district;
            foreach (array_unique(array_filter(array_map(ArabicText::phraseKey(...), [$ar, $en, ...$aliases]))) as $key) {
                $byKey[$key][] = $district;
                $fuzzy[ArabicText::ascii($key)] ??= $key;
            }
        }

        foreach ($byGovernorate as $gov => $list) {
            usort($list, fn (District $a, District $b): int => strcmp($a->nameAr, $b->nameAr));
            $byGovernorate[$gov] = $list;
        }

        return self::$index = [
            'version' => $data['version'], 'all' => $all, 'byCode' => $byCode, 'byKey' => $byKey,
            'governorates' => $governorates, 'byGovernorate' => $byGovernorate, 'fuzzy' => $fuzzy,
        ];
    }
}
