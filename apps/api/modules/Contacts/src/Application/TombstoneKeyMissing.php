<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use RuntimeException;

/**
 * No usable tombstone key: TOMBSTONE_KEY is empty in production, or not valid base64 or too short anywhere. Writing a tombstone refuses
 * (an erasure fails and is retried: its transaction leaves the customer as they were). The message names the setting,
 * never a value.
 */
final class TombstoneKeyMissing extends RuntimeException
{
    public static function unset(): self
    {
        return new self('TOMBSTONE_KEY is not set: "do not message" tombstones (customer erasure) are not written without it in production. Set it (docs/runbooks/app-key-rotation.md, "Tombstone key").');
    }

    /** `base64:` followed by something that isn't base64 (a truncated or mangled paste): said as such, not as "too short". */
    public static function notBase64(): self
    {
        return new self('TOMBSTONE_KEY is not valid base64 after "base64:": "do not message" tombstones are not written with it. Paste it again or generate a new one (docs/runbooks/app-key-rotation.md, "Tombstone key").');
    }

    public static function tooShort(): self
    {
        return new self('TOMBSTONE_KEY is shorter than 32 bytes: "do not message" tombstones are not written with it. Generate a longer one (docs/runbooks/app-key-rotation.md, "Tombstone key").');
    }
}
