<?php

declare(strict_types=1);

namespace Modules\Developer;

use App\Support\Events\IntegrationEvent;
use App\Support\Features\Features;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Modules\Developer\Application\DeveloperPersonalData;
use Modules\Developer\Application\Listeners;
use Modules\Developer\Application\OneTimeCodes;
use Modules\Developer\Http\Middleware\AuthenticateApiKey;
use Modules\Developer\Infrastructure\Console\SweepCommand;
use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\Workspaces\Application\Events\WorkspaceTransferred;

/**
 * The developer platform (WP24: #286, #284, #285, #146, #287, #288, #208): API keys and scopes, the public API's
 * authentication (`api-key:<scope>` middleware, used by other modules' public routes too), webhooks, the messaging and
 * one-time code APIs, Zapier/Make/n8n REST hooks. Behind the `developer_api` feature.
 */
final class DeveloperServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'developer.api.manage' => 'Create and revoke API keys and manage webhooks (a key can do what its scopes allow, up to what you can do)',
        ];
    }

    protected function bootModule(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('api-key', AuthenticateApiKey::class);
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'developer');
        app(PersonalDataRegistry::class)->register(DeveloperPersonalData::class); // privacy requests (#293)

        if ($this->app->runningInConsole()) {
            $this->commands([SweepCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('developer:sweep')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('developer:sweep'));
            $schedule->command('developer:sweep --prune')->dailyAt('04:50')->onOneServer()->withoutOverlapping(Overlap::minutes('developer:sweep --prune'));
        });

        Event::listen(OrderChanged::class, [Listeners::class, 'orderChanged']);
        Event::listen(OrderDeliveryChanged::class, [Listeners::class, 'deliveryChanged']);
        Event::listen(ConversationAssigned::class, [Listeners::class, 'conversationAssigned']);
        // each batch of customers' messages comes by here: the listeners are built only where the feature is on
        Event::listen(CustomersWrote::class, function (CustomersWrote $e): void {
            if (Features::enabled('developer_api', $e->workspaceId)) {
                app(Listeners::class)->customersWrote($e);
            }
        });
        Event::listen(MessagesLogged::class, function (MessagesLogged $e): void {
            if (Features::enabled('developer_api', $e->workspaceId)) {
                app(Listeners::class)->messagesLogged($e);
            }
        });
        Event::listen(IntegrationEvent::class, [Listeners::class, 'integration']);
        // moved to another organization without its people (#373): the previous owners' keys and webhooks stop
        Event::listen(WorkspaceTransferred::class, [Listeners::class, 'workspaceTransferred']);
        // a one-time code's WhatsApp message failed: the SMS fallback (#287)
        Event::listen(MessageStatusChanged::class, function (MessageStatusChanged $e): void {
            if ($e->status === MessageStatus::Failed && Features::enabled('developer_api', $e->workspaceId)) {
                app(TenantContext::class)->run($e->workspaceId, fn () => app(OneTimeCodes::class)->fallBack($e->messageId));
            }
        });
    }
}
