<?php

declare(strict_types=1);

namespace Modules\Contacts;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Contacts\ContactMergeSteps;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Contacts\Application\ContactBlockList;
use Modules\Contacts\Application\ContactsMergeStep;
use Modules\Contacts\Application\ContactsPersonalData;
use Modules\Contacts\Application\RevokeConsentOnStopWords;
use Modules\Contacts\Infrastructure\Console\ContactsTickCommand;
use Modules\Contacts\Infrastructure\Console\ExpireExportsCommand;
use Modules\Contacts\Infrastructure\Console\RekeyTombstonesCommand;
use Modules\Contacts\Infrastructure\Console\ScanDuplicatesCommand;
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
            'contacts.contacts.update' => "Edit a contact's name, email, language and custom attributes, and flag them as risky",
            'contacts.contacts.block' => 'Block and unblock contacts (spam, abuse): no automatic messages, hidden from the inbox',
            'contacts.contacts.import' => 'Import contacts from a CSV file',
            'contacts.contacts.export' => 'Export contacts to a CSV file',
            'contacts.attributes.manage' => 'Define the custom contact attributes',
            // CRM depth (WP27, the `crm` feature)
            'contacts.segments.view' => 'See dynamic segments and who is in them',
            'contacts.segments.manage' => 'Create, change and delete dynamic segments',
            'contacts.deals.view' => 'See the sales pipeline and its deals',
            'contacts.deals.manage' => 'Create, move and close deals',
            'contacts.pipeline.manage' => 'Change the pipeline stages and the lost reasons',
            'contacts.tasks.view' => "See the team's tasks and follow-ups",
            'contacts.tasks.manage' => 'Create tasks and follow-ups, and complete their own',
            'contacts.tasks.assign' => "Give tasks to others and change anyone's task",
            'contacts.contacts.merge' => 'Find duplicate customers, merge them and undo a merge',
        ];
    }

    protected function registerModule(): void
    {
        $this->app->bind(BlockedNumbers::class, ContactBlockList::class);
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'contacts');
        // its part of a customer merge (#273)
        app(ContactMergeSteps::class)->register('contacts', ContactsMergeStep::class);
        app(PersonalDataRegistry::class)->register(ContactsPersonalData::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireExportsCommand::class, ContactsTickCommand::class, RekeyTombstonesCommand::class, ScanDuplicatesCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('contacts:expire-exports')->hourly()->onOneServer()->withoutOverlapping(Overlap::minutes('contacts:expire-exports'));
            // task reminders (#272)
            $schedule->command('contacts:tick')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('contacts:tick'));
            // possible duplicate customers (#273), at night
            $schedule->command('contacts:scan-duplicates')->dailyAt('02:10')->onOneServer()->withoutOverlapping(Overlap::minutes('contacts:scan-duplicates'));
        });

        // Synchronous, inside the transaction that logs the messages (see MessagesLogged). After every module's own: the inbox's locks
        // the batch's contacts in one order (and announces the new ones), stop words then write to contacts that are locked already.
        $this->app->booted(static fn () => Event::listen(MessagesLogged::class, RevokeConsentOnStopWords::class));
    }
}
