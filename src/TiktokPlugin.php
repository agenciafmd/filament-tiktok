<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok;

use Agenciafmd\Tiktok\Http\Controllers\TiktokCallbackController;
use Agenciafmd\Tiktok\Resources\TiktokVideos\TiktokVideoResource;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Illuminate\Support\Facades\Route;

final class TiktokPlugin implements Plugin
{
    public static function make(): static
    {
        return resolve(self::class);
    }

    public function getId(): string
    {
        return 'tiktok';
    }

    public function register(Panel $panel): void
    {
        $panel
            ->resources([
                TiktokVideoResource::class,
            ])
            ->authenticatedRoutes(static function (): void {
                Route::get('tiktok/callback', TiktokCallbackController::class)
                    ->name('tiktok.callback');
            });
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
