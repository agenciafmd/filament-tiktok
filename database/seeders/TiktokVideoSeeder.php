<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Database\Seeders;

use Agenciafmd\Tiktok\Database\Factories\TiktokVideoFactory;
use Agenciafmd\Tiktok\Models\TiktokVideo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

final class TiktokVideoSeeder extends Seeder
{
    public function run(): void
    {
        TiktokVideo::query()
            ->truncate();

        Storage::deleteDirectory(config()->string('laravel-tiktok.cover_directory'));

        TiktokVideoFactory::new()
            ->active()
            ->count(12)
            ->create();
    }
}
