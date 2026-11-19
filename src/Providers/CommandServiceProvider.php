<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Providers;

use Agenciafmd\Tiktok\Commands\SyncTiktokVideos;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class CommandServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            SyncTiktokVideos::class,
        ]);

        $this->app->booted(function (): void {
            $schedule = $this->app->make(Schedule::class);
            $minutes = config()->string('filament-admix.schedule.minutes', '00');

            $schedule->command('tiktok:sync')
                ->withoutOverlapping()
                ->hourlyAt(max(0, min(59, (int) $minutes)))
                ->appendOutputTo(storage_path('logs/command-tiktok-sync-' . date('Y-m-d') . '.log'));
        });
    }
}
