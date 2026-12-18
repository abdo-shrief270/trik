<?php

declare(strict_types=1);

namespace Modules\Addresses\Http\Controllers;

use App\Support\Sharding\Catalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Addresses\Application\Districts;
use Modules\Addresses\Application\GulfPlaces;
use Modules\Addresses\Domain\ArabicText;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\District;
use Modules\Addresses\Domain\Governorate;
use Modules\Addresses\Domain\Place;

/**
 * The local address data (#90): a governorate's districts for the picker, or a fuzzy search by name. With
 * a Gulf `country` (SA, AE, KW, QA, BH, OM; #296): a region's cities and areas (`region=SA-01`), or the search.
 */
final class DistrictController
{
    public function index(Request $request, Districts $districts, GulfPlaces $gulf): JsonResponse
    {
        if (in_array($request->query('country'), array_map(fn (Country $c): string => $c->value, GulfPlaces::COUNTRIES), true)) {
            return $this->gulf($request, $gulf);
        }

        $data = $request->validate([
            'governorate' => ['required_without:q', 'nullable', 'string', Rule::enum(Governorate::class)],
            'q' => ['required_without:governorate', 'nullable', 'string', 'min:2', 'max:60'],
            'country' => ['sometimes', 'string', Rule::in([Districts::COUNTRY])],
        ]);
        $governorate = isset($data['governorate']) ? Governorate::from($data['governorate']) : null;
        $q = isset($data['q']) ? implode(' ', array_filter(array_map(ArabicText::key(...), preg_split('/\s+/u', ArabicText::display($data['q'])) ?: []))) : '';

        if ($q === '') {
            $list = $governorate === null ? [] : $districts->forGovernorate($governorate);
        } else {
            // trigram similarity on every spelling (pg_trgm), best first; the rows are the same as the data file's
            $codes = Catalog::table('addresses_districts')
                ->where('country', Districts::COUNTRY)
                ->when($governorate !== null, fn ($query) => $query->where('governorate', $governorate?->value))
                ->where(fn ($query) => $query->whereRaw('? <% search', [$q])->orWhere('search', 'like', '%'.addcslashes($q, '%_\\').'%'))
                ->orderByRaw('word_similarity(?, search) desc', [$q])
                ->orderBy('code')
                ->limit(20)
                ->pluck('code');
            $list = array_values(array_filter(array_map(fn (mixed $c): ?District => $districts->byCode((string) $c), $codes->all())));
        }

        return response()->json([
            'data' => array_map(fn (District $d): array => $d->toArray(), $list),
            'meta' => ['country' => Districts::COUNTRY, 'version' => $districts->version()],
        ]);
    }

    private function gulf(Request $request, GulfPlaces $gulf): JsonResponse
    {
        $country = Country::from((string) $request->query('country'));
        $codes = array_map(fn ($r): string => $r->code, $gulf->regions($country));
        $data = $request->validate([
            'country' => ['required', 'string'],
            'region' => ['required_without:q', 'nullable', 'string', Rule::in($codes)],
            'q' => ['required_without:region', 'nullable', 'string', 'min:2', 'max:60'],
        ]);
        $region = $data['region'] ?? null;
        $q = isset($data['q']) ? implode(' ', array_filter(array_map(ArabicText::key(...), preg_split('/\s+/u', ArabicText::display($data['q'])) ?: []))) : '';

        if ($q === '') {
            $list = $region === null ? [] : $gulf->places($country, $region);
        } else {
            $found = Catalog::table('addresses_districts')
                ->where('country', $country->value)
                ->when($region !== null, fn ($query) => $query->where('governorate', $region))
                ->where(fn ($query) => $query->whereRaw('? <% search', [$q])->orWhere('search', 'like', '%'.addcslashes($q, '%_\\').'%'))
                ->orderByRaw('word_similarity(?, search) desc', [$q])
                ->orderBy('code')
                ->limit(20)
                ->pluck('code');
            $list = array_values(array_filter(array_map(fn (mixed $c): ?Place => $gulf->place((string) $c), $found->all())));
        }

        return response()->json([
            'data' => array_map(fn (Place $p): array => $p->toArray(), $list),
            'meta' => ['country' => $country->value, 'version' => $gulf->version($country)],
        ]);
    }
}
