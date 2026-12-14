<?php

declare(strict_types=1);

namespace Modules\Contacts;

use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use Illuminate\Support\Facades\Event;
use Modules\Contacts\Application\ContactsPersonalData;
use Modules\Contacts\Application\RevokeConsentOnStopWords;
use Modules\WhatsApp\Application\Events\MessagesLogged;

/** Customer profiles (one contact per WhatsApp number, created as customers write in) and the consent ledger. */
final class ContactsServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'contacts.contacts.view' => 'See contacts (customers) and search them by phone',
            'contacts.consent.view' => "See a contact's marketing consent and its history",
            // #85: without it, customers' phones and emails are masked in every API response (App\Support\Privacy\PersonalDataMask)
            'contacts.pii.view' => "See customers' full phone numbers and emails (masked without it)",
            'contacts.consent.manage' => "Record or revoke a contact's consent, and import opted-in numbers",
        ];
    }

    protected function bootModule(): void
    {
        app(PersonalDataRegistry::class)->register(ContactsPersonalData::class);

        // Synchronous, inside the transaction that logs the messages (see MessagesLogged).
        Event::listen(MessagesLogged::class, RevokeConsentOnStopWords::class);
    }
}
