<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/** Where the consent applies. WhatsApp only today; Instagram and Messenger (#81, #82) will add theirs. */
enum ConsentChannel: string
{
    case WhatsApp = 'whatsapp';
}
