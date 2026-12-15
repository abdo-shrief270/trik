<?php

declare(strict_types=1);

namespace App\Support\Messaging;

/**
 * Personal tracked links in campaign messages (#128). A campaign's template components carry a marker where a tracked
 * link goes (`{{trik-link:<code>:url}}` in a body variable, `{{trik-link:<code>:suffix}}` in a URL button); the
 * broadcast drain asks this, per recipient, to put that recipient's own short link there. Implemented by the Channels
 * module; reads the active workspace.
 */
interface PersonalLinks
{
    public const string MARKER = '{{trik-link:';

    /**
     * The components with every marker replaced by the recipient's link (unknown markers become the plain link).
     *
     * @param  list<array<string, mixed>>  $components  Cloud API template components
     * @return list<array<string, mixed>>
     */
    public function personalise(array $components, string $phoneDigits): array;
}
