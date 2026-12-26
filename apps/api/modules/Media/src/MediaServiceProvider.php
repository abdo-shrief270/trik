<?php

declare(strict_types=1);

namespace Modules\Media;

use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Media\Application\Contracts\VirusScanner;
use Modules\Media\Application\MediaPersonalData;
use Modules\Media\Infrastructure\Console\PruneCommand;
use Modules\Media\Infrastructure\Scanners\ClamAvScanner;
use Modules\Media\Infrastructure\Scanners\FakeScanner;
use Modules\Media\Infrastructure\Scanners\NoScanner;

/** Media storage, signed links and virus scanning (#94); used by WhatsApp (#65) and Payments (#563). */
final class MediaServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        $this->app->bind(VirusScanner::class, function (): VirusScanner {
            /** @var array{socket?: string|null, host?: string, port?: int, timeout?: int, chunk_bytes?: int} $clamav */
            $clamav = (array) config('media.scanner.clamav', []);

            return match ((string) config('media.scanner.driver', 'clamav')) {
                'none' => new NoScanner,
                'fake' => new FakeScanner,
                default => new ClamAvScanner($clamav),
            };
        });
    }

    protected function bootModule(): void
    {
        app(PersonalDataRegistry::class)->register(MediaPersonalData::class); // privacy requests (#293)

        if ($this->app->runningInConsole()) {
            $this->commands([PruneCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('media:prune')->dailyAt('04:55')->onOneServer()->withoutOverlapping(Overlap::minutes('media:prune'));
        });
    }
}
