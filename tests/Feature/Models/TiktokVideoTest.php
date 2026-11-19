<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Models;

use Agenciafmd\Tiktok\Database\Factories\TiktokVideoFactory;
use Agenciafmd\Tiktok\Models\TiktokVideo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

it('lists only the active videos from the most recent to the oldest', function (): void {
    Storage::fake();
    $older = TiktokVideoFactory::new()->active()->create(['published_at' => now()->subDays(2)]);
    $newer = TiktokVideoFactory::new()->active()->create(['published_at' => now()->subDay()]);
    TiktokVideoFactory::new()->inactive()->create(['published_at' => now()]);

    $videos = TiktokVideo::query()->isActive()->sort()->get();

    expect($videos->modelKeys())->toBe([$newer->getKey(), $older->getKey()]);
});

it('exposes the public url of the stored cover', function (): void {
    Storage::fake();
    $video = TiktokVideoFactory::new()->create(['tiktok_id' => '7300000000000000001']);

    expect($video->cover)->toBe('tiktok/7300000000000000001.jpg')
        ->and($video->cover_url)->toBe(Storage::url('tiktok/7300000000000000001.jpg'));

    Storage::assertExists('tiktok/7300000000000000001.jpg');
});

it('falls back to the description when the video has no title', function (): void {
    Storage::fake();
    $video = TiktokVideoFactory::new()->withoutCover()->create([
        'title' => null,
        'description' => "Bastidores   do\nlançamento",
    ]);

    expect($video->display_title)->toBe('Bastidores do lançamento')
        ->and($video->cover_url)->toBeNull();
});
