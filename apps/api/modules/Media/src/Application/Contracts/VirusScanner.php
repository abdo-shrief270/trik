<?php

declare(strict_types=1);

namespace Modules\Media\Application\Contracts;

use Modules\Media\Application\Exceptions\ScannerUnavailable;
use Modules\Media\Domain\ScanResult;

/** Checks a file for malware before anyone sees or sends it (#94). One adapter per engine: ClamAV, none, fake. */
interface VirusScanner
{
    /** clamav, none, fake: recorded on each file */
    public function name(): string;

    /** @throws ScannerUnavailable when the engine can't give an answer now (down, timed out, file over its limit) */
    public function scan(string $path): ScanResult;
}
