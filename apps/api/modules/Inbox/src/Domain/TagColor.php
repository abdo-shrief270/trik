<?php

declare(strict_types=1);

namespace Modules\Inbox\Domain;

/** The fixed palette for tags (#68). No lime: in Trik lime only ever means "confirmed". */
final class TagColor
{
    public const array ALL = ['gray', 'red', 'orange', 'amber', 'green', 'teal', 'blue', 'indigo', 'purple', 'pink'];
}
