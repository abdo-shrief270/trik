<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\NormalisedAddress;

/** The address confidence columns of an order (#110), from the normaliser (#109). In memory: no query. */
final class AddressScore
{
    public function __construct(private readonly AddressNormaliser $normaliser) {}

    /** @return array{address_confidence: int, address_check: array<string, mixed>} */
    public function columns(Address $address, bool $hasPhone = true): array
    {
        return self::of($this->normaliser->normalise($address, $hasPhone));
    }

    /** @return array{address_confidence: int, address_check: array<string, mixed>} */
    public static function of(NormalisedAddress $read): array
    {
        return ['address_confidence' => $read->confidence->score, 'address_check' => $read->toCheck(AddressNormaliser::lowBelow())];
    }
}
