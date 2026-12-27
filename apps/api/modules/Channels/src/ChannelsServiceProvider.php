<?php

declare(strict_types=1);

namespace Modules\Channels;

use App\Support\Contacts\ContactMergeSteps;
use App\Support\Messaging\PersonalLinks;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Queue\TurnLapsing;
use App\Support\Scheduling\Overlap;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Modules\Channels\Application\ChannelsMergeStep;
use Modules\Channels\Application\ChannelsPersonalData;
use Modules\Channels\Application\EntryPoints;
use Modules\Channels\Application\FailOvertakenReply;
use Modules\Channels\Application\Jobs\AttributeOrder;
use Modules\Channels\Application\PersonalCampaignLinks;
use Modules\Channels\Infrastructure\Console\PruneMetaEventsCommand;
use Modules\Channels\Infrastructure\Meta\FakeMetaMessaging;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\WhatsApp\Application\Events\MessageReceived;

/**
 * Click-to-chat (#139, #128, #129, #243): tracked chat links and QR codes, the website button, campaign click tracking,
 * conversation sources and attribution.
 */
final class ChannelsServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        // one instance per resolve: a drain run keeps its own link keys
        $this->app->bind(PersonalLinks::class, PersonalCampaignLinks::class);
        // per request (and per job): its recorded calls never carry over under Octane
        $this->app->scoped(FakeMetaMessaging::class);
    }

    protected function permissions(): array
    {
        return [
            'channels.links.view' => 'See chat links, QR codes, the website button and their numbers',
            'channels.links.manage' => 'Create, edit and delete chat links and set up the website button',
            'channels.accounts.view' => 'See the connected Facebook Pages, Instagram accounts and website chat widgets',
            'channels.accounts.manage' => 'Connect and disconnect Facebook Pages and Instagram accounts, and set up website chat widgets',
            'channels.identities.link' => 'Link an Instagram, Messenger or website chat person to a customer',
            'channels.comments.view' => 'See comments on Facebook and Instagram posts and ads, and the comment rules',
            'channels.comments.reply' => 'Reply to comments publicly or privately, hide them and mark them done',
            'channels.comments.rules' => 'Create, edit and delete the rules that answer comments automatically',
        ];
    }

    protected function bootModule(): void
    {
        // its part of a customer merge (#273)
        app(ContactMergeSteps::class)->register('channels', ChannelsMergeStep::class);
        RateLimiter::for('channels-public', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('channels.public_per_minute', 1200)))->by('channels-public:'.$request->ip()));
        // the website chat's public API: a first barrier per IP before any database read (finer limits in Webchat). Many visitors of a shop
        // share their mobile network's address
        RateLimiter::for('webchat-public', fn (Request $request): Limit => Limit::perMinute(1200)->by('webchat-public:'.$request->ip()));

        if (! $this->app->routesAreCached()) {
            Route::group([], $this->modulePath().'/src/Http/public.php');
        }

        Event::listen(TurnLapsing::class, FailOvertakenReply::class);
        Event::listen(MessageReceived::class, EntryPoints::messageReceived(...));
        app(PersonalDataRegistry::class)->register(ChannelsPersonalData::class); // privacy requests (#293)

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('channels:prune-meta-events')->dailyAt('04:10')->onOneServer()->withoutOverlapping(Overlap::minutes('channels:prune-meta-events'));
        });
        if ($this->app->runningInConsole()) {
            $this->commands([PruneMetaEventsCommand::class]);
        }
        Event::listen(OrderChanged::class, function (OrderChanged $event): void {
            if ($event->change === 'created') {
                AttributeOrder::dispatch($event->orderId);
            }
        });
    }
}
