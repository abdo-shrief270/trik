<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/** Where a chat link is placed: a tag for the seller's own reading. */
enum ChatLinkSource: string
{
    case Instagram = 'instagram';
    case Facebook = 'facebook';
    case TikTok = 'tiktok';
    case Website = 'website';
    case Google = 'google';
    case Print = 'print';
    case Other = 'other';
}
