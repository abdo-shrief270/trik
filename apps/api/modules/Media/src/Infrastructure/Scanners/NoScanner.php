<?php

declare(strict_types=1);

namespace Modules\Media\Infrastructure\Scanners;

use Modules\Media\Application\Contracts\VirusScanner;
use Modules\Media\Domain\ScanResult;

/** MEDIA_SCANNER=none: an explicit choice to serve files unscanned (`scanner: none` is recorded on each one). */
final class NoScanner implements VirusScanner
{
    public function name(): string
    {
        return 'none';
    }

    public function scan(string $path): ScanResult
    {
        return ScanResult::clean();
    }
}
