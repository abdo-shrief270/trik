<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

/** What a bulk grant did, phone by phone (each valid, unique phone is counted once). */
final readonly class ConsentImportResult
{
    public function __construct(
        /** newly granted (a ledger entry was written) */
        public int $granted = 0,
        /** already granted: nothing written */
        public int $alreadyGranted = 0,
        /** revoked (the customer opted out, or a team member revoked it): an import never grants these again */
        public int $optedOut = 0,
    ) {}

    public function plus(self $other): self
    {
        return new self($this->granted + $other->granted, $this->alreadyGranted + $other->alreadyGranted, $this->optedOut + $other->optedOut);
    }
}
