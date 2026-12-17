<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Platform\Application\Demo\EgyptianFake;

/**
 * A made-up Egyptian customer (#93). Create inside a workspace (TenantContext::run): the workspace comes from it.
 *
 * @extends Factory<Contact>
 */
final class ContactFactory extends Factory
{
    protected $model = Contact::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'phone' => EgyptianFake::mobile(),
            'name' => EgyptianFake::name(),
            'language' => 'ar',
        ];
    }

    public function english(): self
    {
        return $this->state(fn (): array => ['name' => EgyptianFake::name('en'), 'language' => 'en']);
    }
}
