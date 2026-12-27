<?php

declare(strict_types=1);

namespace Modules\Inbox;

use App\Support\Inbox\WorkspaceBadges;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Realtime\Live;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Inbox\Application\BadgeCounts;
use Modules\Inbox\Application\Channels;
use Modules\Inbox\Application\InboxPersonalData;
use Modules\Inbox\Application\RecordConversationActivity;
use Modules\Inbox\Application\RecordFreeWindows;
use Modules\Inbox\Infrastructure\Console\RecountBadgesCommand;
use Modules\Inbox\Infrastructure\Console\WakeSnoozedCommand;
use Modules\WhatsApp\Application\Events\FreeEntryWindowsSeen;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;

/** The team inbox: one conversation per customer, the messaging window, assignment, notes, quick replies, tags, snooze. */
final class InboxServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'inbox.conversations.view' => 'See conversations and their messages',
            'inbox.conversations.reply' => 'Reply to customers, take conversations, close and reopen them',
            'inbox.conversations.assign' => 'Assign conversations to anyone on the team',
            'inbox.notes.create' => 'Write internal notes and mention teammates',
            'inbox.notes.delete_any' => 'Delete anyone\'s internal notes',
            'inbox.quick_replies.manage' => 'Manage the team\'s shared quick replies',
            'inbox.tags.manage' => 'Manage the tag list for conversations',
        ];
    }

    protected function registerModule(): void
    {
        $this->app->bind(WorkspaceBadges::class, BadgeCounts::class);
    }

    protected function bootModule(): void
    {
        app(PersonalDataRegistry::class)->register(InboxPersonalData::class); // privacy requests (#293)

        if ($this->app->runningInConsole()) {
            $this->commands([RecountBadgesCommand::class, WakeSnoozedCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('inbox:recount-badges')->dailyAt('03:40')->onOneServer()->withoutOverlapping(Overlap::minutes('inbox:recount-badges'));
            $schedule->command('inbox:wake-snoozed')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('inbox:wake-snoozed'));
        });

        // Synchronous, inside the transaction that logs the messages (see MessagesLogged).
        Event::listen(MessagesLogged::class, RecordConversationActivity::class);
        Event::listen(FreeEntryWindowsSeen::class, RecordFreeWindows::class);
        // sent, delivered, read, failed: the ticks of an open chat (a campaign's own messages have no such event)
        Event::listen(MessageStatusChanged::class, static fn (MessageStatusChanged $e) => Live::these(Channels::inbox($e->workspaceId), 'message.status', $e->messageId));
    }
}
