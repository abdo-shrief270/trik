<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/** A contact's consent for one channel and purpose. `None`: nothing recorded yet (never stored). */
enum ConsentStatus: string
{
    case Granted = 'granted';
    case Revoked = 'revoked';
    case None = 'none';
}
