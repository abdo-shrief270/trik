<?php

declare(strict_types=1);

namespace Modules\Channels;

use App\Support\Contacts\ContactMergeSteps;
use App\Support\Messaging\PersonalLinks;
use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Modules\Channels\Application\ChannelsMergeStep;
use Modules\Channels\Application\EntryPoints;
use Modules\Channels\Application\Jobs\AttributeOrder;
use Modules\Channels\Application\PersonalCampaignLinks;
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
    }

    protected function permissions(): array
    {
        return [
            'channels.links.view' => 'See chat links, QR codes, the website button and their numbers',
            'channels.links.manage' => 'Create, edit and delete chat links and set up the website button',
        ];
    }

    protected function bootModule(): void
    {
        // its part of a customer merge (#273)
        app(ContactMergeSteps::class)->register('channels', ChannelsMergeStep::class);
        RateLimiter::for('channels-public', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('channels.public_per_minute', 60)))->by('channels-public:'.$request->ip()));

        if (! $this->app->routesAreCached()) {
            Route::group([], $this->modulePath().'/src/Http/public.php');
        }

        Event::listen(MessageReceived::class, [EntryPoints::class, 'messageReceived']);
        Event::listen(OrderChanged::class, function (OrderChanged $event): void {
            if ($event->change === 'created') {
                AttributeOrder::dispatch($event->orderId);
            }
        });
    }
}
