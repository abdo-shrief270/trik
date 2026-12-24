<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\Channels\Infrastructure\Models\WebsiteButton;
use Modules\WhatsApp\Application\NumberDirectory;

/**
 * The address a "chat with us" button in the workspace's shop opens: the chat link of its website button when it has one
 * (the clicks are counted, and changing the link's number changes the button), otherwise wa.me with the workspace's number.
 * Null while no number is connected. Call inside the workspace.
 */
final class ShopChatAddress
{
    public function __construct(private readonly NumberDirectory $numbers) {}

    public function url(): ?string
    {
        $button = WebsiteButton::query()->first();
        $link = $button === null ? null : ChatLink::query()->whereKey($button->chat_link_id)->where('active', true)->first();
        if ($link !== null && $this->numbers->phoneDigits($link->number_id) !== null) {
            return ChatLinkPresenter::shortUrl('c/'.$link->code.'?v=b');
        }
        $numberId = $this->numbers->defaultNumberId();
        $phone = $numberId === null ? null : $this->numbers->phoneDigits($numberId);

        return $phone === null ? null : 'https://wa.me/'.$phone;
    }
}
