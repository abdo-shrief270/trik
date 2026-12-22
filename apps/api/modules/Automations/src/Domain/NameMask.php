<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/**
 * A customer's name as a person without `contacts.contacts.view` sees it in run history and test runs (review
 * follow-up): the first letter and dots (`M•••`), so a marketer can tell runs apart without reading the customer list
 * through automations.
 */
final class NameMask
{
    public static function mask(?string $name): ?string
    {
        $name = $name === null ? '' : trim($name);
        if ($name === '') {
            return null;
        }

        return mb_substr($name, 0, 1, 'UTF-8').'•••';
    }
}
