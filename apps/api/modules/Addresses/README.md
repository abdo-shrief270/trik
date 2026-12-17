# Addresses

Arabic address capture, normalisation, confidence score, local address data.

**Phase:** Launch  ·  **Table prefix:** `addresses_`

Egypt's 27 governorates (`Domain\Governorate`, ISO 3166-2:EG codes, `GET /v1/addresses/governorates`), the
structured `Domain\Address` used on orders (#344), the districts and areas inside each governorate (#90), the
normaliser that reads a free-text address (#109) and its confidence score (#110).

## Local address data (#90)

`data/eg.php` is the source: one row per district, city, markaz, new city or well-known area, keyed to its
governorate, with Arabic and English names and the spellings people use (Franco, without the article, old names,
compounds inside a district). Codes are `<governorate>.<slug>` (`C.nasr-city`, `ALX.smouha`). The file has a
`country` (Gulf countries later get their own file) and a `version`; changing a row means bumping the version and
adding a migration that calls `DistrictSeed::sync()`.

- `addresses_districts` (catalog reference data, a copy in every database, seeded by its migration; the app role can
  only read it) adds a `pg_trgm` index for fuzzy search.
- `Application\Districts` keeps the same file in memory (immutable, Octane-safe) for the normaliser and the picker.

Coverage (version 2026.12.1, 334 places): every governorate. Cairo 49, Giza 24, Alexandria 38, Qalyubia 12,
Sharqia 18, Dakahlia 19, Gharbia 8, Monufia 10, Beheira 16, Kafr El Sheikh 10, Damietta 8, Port Said 7,
Ismailia 7, Suez 5, Faiyum 6, Beni Suef 7, Minya 9, Asyut 11, Sohag 12, Qena 8, Luxor 7, Aswan 7, Red Sea 7,
New Valley 5, Matrouh 9, North Sinai 6, South Sinai 9. Dense in Greater Cairo and Alexandria (districts, new cities,
big compounds); elsewhere the capital, the markaz towns and the main tourist areas. Not yet: villages, courier zone
codes (#109 follow-up), Gulf countries.

## Normalisation and confidence (#109, #110)

`AddressNormaliser::parse($text)` / `normalise(Address)` returns a `NormalisedAddress`: a structured address (the
raw text kept), the matched district, where the governorate came from (`structured`, `text`, `district`), and an
`AddressConfidence` (0–100, the reasons' points sum to it).

- Text: Arabic-Indic digits, diacritics, tatweel, letter forms (أ إ آ ى ة), the article (`ال`, `el-`), Franco.
- Abbreviations and markers: `ش` (street, or flat after a floor), `ع`/`عمارة`/`برج`/`b` (building), `الدور`/`د`
  (floor, also written out: الثالث), `شقة`/`flat` (apartment), `م` + word (مدينة), `بجوار`/`امام`/`near` (landmark).
- Places: the longest governorate or district name first (up to five words), aliases, then a typo-tolerant match
  (Levenshtein 1, or 2 for long names). A governorate the text names wins over one a district implies
  (`governorate_conflict` lowers the score).

| Reason | Points |
|---|---|
| `governorate_matched` / `governorate_from_district` | 25 / 20 |
| `governorate_conflict` | −20 |
| `district_matched` / `district_fuzzy` / `area_unknown` | 25 / 15 / 10 |
| `street_present`, `building_number`, `landmark`, `floor_or_apartment` | 20, 10, 10, 5 |
| `phone_present`, `location_pin` | 5, 15 |

Under `ADDRESS_LOW_CONFIDENCE` (default 60) is "low": the order's next action becomes `fix_address`, Risk counts
`address_incomplete`, and the confirmation flow asks for the address in chat. Measured: 284/284 governorates right
on the labelled samples in `tests/Fixtures/eg-addresses.txt` (the test requires 95%), about 10,000 addresses a
second on one core.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `Domain\Address`, `Domain\Governorate` | structured address and governorates |
| `AddressRules::for($prefix)` | request validation for an address |
| `Districts` | the district data in memory: by governorate, by code, by spelling, closest match |
| `AddressNormaliser` | read an address, score it (`lowBelow()` is the threshold) |
| `AddressReasons` | the Arabic and English text for each reason |

## HTTP API (signed in)

| Method | Path | Notes |
|---|---|---|
| GET | `/v1/addresses/governorates` | the 27 |
| GET | `/v1/addresses/districts?governorate=C` or `?q=…` | the picker; `q` searches every spelling (trigram), best first, 20 |
| POST | `/v1/addresses/parse` `{text, governorate?}` | the parse and score, stores nothing (a paste box) |

## Events

| Emits | Listens to |
|---|---|
| none | none |

## Gulf countries (#296, flag `gulf` for workspaces)

`data/sa.php` (Saudi Arabia: 13 regions `SA-01`…`SA-14`, ISO 3166-2 with the prefix) and `data/ae.php` (the UAE's 7
emirates, `AE-AZ`, `AE-DU`…) with each region's main cities and best-known districts (`<region>.<slug>`). `GulfPlaces`
reads them in memory; `GulfSeed` copies them into `addresses_districts` (country `SA`/`AE`, `governorate` = the region
code) for the search, by the migration that ships a version. `Places` answers for Egypt and the Gulf (is it a region,
a district, which region). Coverage is the main places, not every district (see the file headers).

`Country` (EG, SA, AE): calling code (20, 966, 971), the national mobile pattern and an example, currency (EGP, SAR, AED),
time zone. `Currency::minorDigits`: amounts are integers in minor units; 2 digits, 3 for KWD, BHD, OMR, JOD, TND, LYD, IQD.

| | |
|---|---|
| `GET /v1/addresses/countries` | the three countries with those details |
| `GET /v1/addresses/regions?country=` | Egypt's governorates or a Gulf country's regions |
| `GET /v1/addresses/districts?country=SA\|AE&region=` or `&q=` | a region's places, or a search (trigram, at most 20) |
