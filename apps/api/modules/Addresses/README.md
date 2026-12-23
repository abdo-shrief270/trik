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
| `WorkspaceCountries` | the workspace's country and its calling code, read once per workspace for a request or job (scoped) |

## HTTP API (signed in)

| Method | Path | Notes |
|---|---|---|
| GET | `/v1/addresses/governorates` | the 27 |
| GET | `/v1/addresses/districts?governorate=C` or `?q=…` | the picker; `q` searches every spelling (trigram), best first, 20 |
| POST | `/v1/addresses/parse` `{text, governorate?}` | the parse and score, stores nothing (a paste box) |

## Events

| Emits | Listens to |
|---|---|
| none | `Workspaces\WorkspaceCountryChanged` (forgets the workspace's memoised country) |

## Gulf countries (#296, flag `gulf` for workspaces)

Six Gulf countries, each in `data/<country>.php` (ISO 3166-2 codes written with the country prefix, Arabic and English
names, spellings, and each region's main cities and best-known areas, `<region>.<slug>`):

| Country | File | First-level regions | Places (2026.12.1) |
|---|---|---|---|
| Saudi Arabia | `sa.php` | 13 regions `SA-01`…`SA-12`, `SA-14` | 40 |
| United Arab Emirates | `ae.php` | 7 emirates `AE-AZ`, `AE-DU`, `AE-SH`, `AE-AJ`, `AE-UQ`, `AE-RK`, `AE-FU` | 28 |
| Kuwait | `kw.php` | 6 governorates `KW-KU`, `KW-HA`, `KW-FA`, `KW-AH`, `KW-JA`, `KW-MU` | 32 |
| Qatar | `qa.php` | 8 municipalities `QA-DA`, `QA-RA`, `QA-WA`, `QA-KH`, `QA-MS`, `QA-US`, `QA-ZA`, `QA-SH` | 29 |
| Bahrain | `bh.php` | 4 governorates `BH-13`, `BH-14`, `BH-15`, `BH-17` | 25 |
| Oman | `om.php` | 11 governorates `OM-MA`, `OM-ZU`, `OM-MU`, `OM-BU`, `OM-DA`, `OM-BS`, `OM-BJ`, `OM-SS`, `OM-SJ`, `OM-ZA`, `OM-WU` | 33 |

`GulfPlaces` reads them in memory (regions, places, the spelling keys and a typo index); `GulfSeed` copies them into
`addresses_districts` (country code, `governorate` = the region code) for the search, by the migration that ships a
version (`2026_12_28_000400` SA and AE, `2026_12_31_000210` KW, QA, BH, OM). `Places` answers for every country (is it a
region, a district, which region, `nameOf()`). Coverage is the main places, not every district (see the file headers).
Egyptian codes have no prefix, so Egypt's Beheira (`BH`) and Bahrain's governorates (`BH-13`) never mix
(`Country::ofRegion`).

`Country` (EG, SA, AE, KW, QA, BH, OM): calling code (20, 966, 971, 965, 974, 973, 968), the national mobile pattern and
an example, currency (EGP, SAR, AED, KWD, QAR, BHD, OMR), time zone, `ofPhone()` (a number's country) and `ofRegion()`.
Kuwait, Qatar, Bahrain and Oman write local numbers as 8 digits without a trunk 0: in a workspace of one of them,
`PhoneNumber` reads 8 bare digits as a local number. `Currency::minorDigits`: amounts are integers in minor units;
2 digits, 3 for KWD, BHD, OMR, JOD, TND, LYD, IQD.

### Addresses in a Gulf country

`Domain\Address` carries `country` and `region` (the region code, any country). An Egyptian address is stored exactly as
before (no `country` key: absent means EG; `governorate` the enum). A Gulf address is stored with `country`, `region` and
the same code under `governorate`, so every filter, index and report on `address->>'governorate'` (the board, customer
segments, reports, Selling's and Couriers' `governorate` columns) takes Gulf regions without a migration, and the
previous release reads a Gulf address as "no governorate". `AddressRules` (every endpoint that takes an address):
`governorate` or `region` (the same field, two names; both must agree) is an Egyptian governorate or, with `gulf`, a
Gulf region (`RegionRule`); `country` is optional and must match the region; a Gulf country without `gulf` is 422.

**Which country an address is read in** (`AddressCountries`, #590 follow-up: the store's country first):
1. the address's own country or region;
2. otherwise the **workspace's country** (Settings → Localisation; a Gulf one only where the workspace has `gulf`, else
   Egypt): an Egyptian store's order from a Saudi number with "12 شارع التحرير الدقي" stays Egyptian;
3. the customer's phone counts only when it is from another country Trik has data for (Egypt, or a Gulf one with `gulf`)
   **and** the address text, read in that country, names a region there with more confidence than it reads in the
   store's country (the address says otherwise: "السالمية قطعة 5" from a Kuwaiti number at an Egyptian store is read in
   Kuwait, although "قطعة" alone fuzzily matches a Cairo district).
Orders do this when an order is recorded and when an address is fixed, so such a store order from a Kuwaiti number is
stored with `country: KW` and scored against Kuwait's places. It costs two extra parses only for a phone from another
country than the store's.
The store's country is read through `WorkspaceCountries` (bound `scoped`: Octane drops it after each request and the
queue worker before each job; keyed by workspace id; forgotten on `WorkspaceCountryChanged`), so a webhook drain or a
store backfill that records many orders reads the `workspaces` row once per workspace, not once or twice per order.
Orders' `RecordOrder` and the public orders API take the calling code of a typed local number from it too.

**Reading a Gulf address** (`AddressNormaliser`): the same passes as Egypt's (markers, longest names first, then a
misspelling within Levenshtein 1, or 2 for long names), against the country's regions and places; the country names
("السعودية", "Kuwait") and "region", "emirate", "wilayat" are not taken for a street. The place it matched is
`NormalisedAddress::$place` (shown as `check.district` like an Egyptian district), the reasons and points are Egypt's.
`CustomerAddressReader` is what the chat capture (Confirmation) and the delivery rescue (Couriers) use: the order's
country, else the store's unless the reply names a place in the phone's country (the rule above, on the reply's text),
and the store's region when the reply names none.

| | |
|---|---|
| `GET /v1/addresses/countries` | the seven countries with those details |
| `GET /v1/addresses/regions?country=` | Egypt's governorates or a Gulf country's regions |
| `GET /v1/addresses/districts?country=SA\|AE\|KW\|QA\|BH\|OM&region=` or `&q=` | a region's places, or a search (trigram, at most 20) |
| `POST /v1/addresses/parse {text, country?, governorate?}` | a Gulf `country` reads the text with its data (`gulf`) |

Not yet: national address / PACI / zone-street-building number formats as structured fields (they stay in the street
text), villages, and courier-specific zone codes.
