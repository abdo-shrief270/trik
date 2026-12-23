<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

/** Who an email goes to: the address, the name to greet ('' when they have no Trik account) and the language to write in. */
final readonly class MailRecipient
{
    public function __construct(public string $email, public string $name, public string $locale) {}
}
