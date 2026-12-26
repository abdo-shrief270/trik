<?php

declare(strict_types=1);

namespace Modules\Media\Application;

/** Whether the virus scanner is set up on this server, from its settings (nothing is scanned or called). */
final class Scanning
{
    /** The address the settings have until somebody sets ClamAV's own: inside a container nothing answers there. */
    private const array NOBODY = ['', '127.0.0.1', '::1', 'localhost'];

    public static function ready(): bool
    {
        return config('media.scanner.driver') === 'clamav'
            && ((string) config('media.scanner.clamav.socket') !== '' || ! in_array((string) config('media.scanner.clamav.host'), self::NOBODY, true));
    }
}
