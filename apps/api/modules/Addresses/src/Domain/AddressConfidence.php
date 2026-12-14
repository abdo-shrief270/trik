<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/**
 * How sure we are that a courier can deliver to an address (#110), 0–100 with the reasons that make it up: the points
 * of the reasons sum to the score, clamped. Below LOW the order's next action is fix_address and the confirmation flow
 * asks the customer (#108).
 */
final readonly class AddressConfidence
{
    public const LOW = 60;

    public const POINTS = [
        'governorate_matched' => 25,       // given by the store, or named in the text
        'governorate_from_district' => 20, // only inferred from the district
        'governorate_conflict' => -20,     // the text names a district of another governorate
        'district_matched' => 25,          // a district / city / area of the dataset
        'district_fuzzy' => 15,            // the same, misspelt
        'area_unknown' => 10,              // an area we don't know (still something for the courier)
        'street_present' => 20,
        'building_number' => 10,
        'landmark' => 10,
        'floor_or_apartment' => 5,
        'phone_present' => 5,
        'location_pin' => 15,              // the customer sent a WhatsApp location
    ];

    /** @param list<array{code: string, points: int}> $reasons */
    private function __construct(public int $score, public array $reasons) {}

    /** @param list<string> $codes reasons that apply, in order */
    public static function of(array $codes): self
    {
        $reasons = [];
        $sum = 0;
        foreach (array_values(array_unique($codes)) as $code) {
            $points = self::POINTS[$code] ?? 0;
            $reasons[] = ['code' => $code, 'points' => $points];
            $sum += $points;
        }

        return new self(max(0, min(100, $sum)), $reasons);
    }

    public function isLow(int $threshold = self::LOW): bool
    {
        return $this->score < $threshold;
    }
}
