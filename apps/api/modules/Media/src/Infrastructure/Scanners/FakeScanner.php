<?php

declare(strict_types=1);

namespace Modules\Media\Infrastructure\Scanners;

use Modules\Media\Application\Contracts\VirusScanner;
use Modules\Media\Application\Exceptions\ScannerUnavailable;
use Modules\Media\Domain\ScanResult;

/**
 * Tests and local development: the EICAR test string is "infected", everything else clean. Never a verdict in
 * production (files would stay pending there rather than pass unscanned).
 */
final class FakeScanner implements VirusScanner
{
    public const EICAR = 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

    public function name(): string
    {
        return 'fake';
    }

    public function scan(string $path): ScanResult
    {
        if (app()->isProduction()) {
            throw new ScannerUnavailable('The fake scanner gives no verdict in production: set MEDIA_SCANNER.');
        }
        $contents = (string) @file_get_contents($path, length: 10 * 1024 * 1024);

        return str_contains($contents, 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE') ? ScanResult::infected('Eicar-Test-Signature') : ScanResult::clean();
    }
}
