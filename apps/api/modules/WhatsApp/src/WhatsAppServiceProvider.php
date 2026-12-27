<?php

declare(strict_types=1);

namespace Modules\WhatsApp;

use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Queue\TurnLapsing;
use App\Support\Scheduling\Overlap;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Modules\WhatsApp\Application\FailOvertakenMessage;
use Modules\WhatsApp\Application\Sending\OpenCalls;
use Modules\WhatsApp\Application\Sending\SettleOpenCalls;
use Modules\WhatsApp\Application\TemplateSendLimit;
use Modules\WhatsApp\Application\WhatsAppPersonalData;
use Modules\WhatsApp\Infrastructure\Console\DispatcherCommand;
use Modules\WhatsApp\Infrastructure\Console\HealthCommand;
use Modules\WhatsApp\Infrastructure\Console\MaintainCommand;
use Modules\WhatsApp\Infrastructure\Console\SweepCommand;
use Modules\WhatsApp\Infrastructure\Console\WakeCommand;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;

final class WhatsAppServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        $this->app->singleton(FakeWhatsApp::class);
        $this->app->singleton(OpenCalls::class);
    }

    protected function permissions(): array
    {
        return [
            'whatsapp.numbers.view' => 'See connected WhatsApp numbers',
            'whatsapp.numbers.manage' => 'Connect and disconnect WhatsApp numbers',
            'whatsapp.templates.view' => 'See message templates',
            'whatsapp.templates.manage' => 'Create and delete message templates',
            'whatsapp.messages.view' => 'Read the message log',
            'whatsapp.messages.send' => 'Send messages',
        ];
    }

    protected function bootModule(): void
    {
        app(PersonalDataRegistry::class)->register(WhatsAppPersonalData::class); // privacy requests (#293)

        SettleOpenCalls::register($this->app->make('events'));

        // a message that held a customer's later ones too long never leaves after them
        Event::listen(TurnLapsing::class, FailOvertakenMessage::class);

        // template sends from people, per workspace (applied by the controllers: see TemplateSendLimit)
        RateLimiter::for(TemplateSendLimit::NAME, fn (Request $request): Limit => TemplateSendLimit::limit($request));
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'whatsapp');

        if ($this->app->runningInConsole()) {
            $this->commands([MaintainCommand::class, SweepCommand::class, HealthCommand::class, WakeCommand::class, DispatcherCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('whatsapp:maintain')->dailyAt('02:15')->onOneServer()->withoutOverlapping(Overlap::minutes('whatsapp:maintain'));
            $schedule->command('whatsapp:sweep')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('whatsapp:sweep'));
            $schedule->command('whatsapp:health')->hourlyAt(23)->onOneServer()->withoutOverlapping(Overlap::minutes('whatsapp:health'));
        });
    }
}
