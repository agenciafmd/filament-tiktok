<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Database\Factories;

use Agenciafmd\Tiktok\Models\TiktokVideo;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Storage;
use Override;

/**
 * @extends Factory<TiktokVideo>
 */
final class TiktokVideoFactory extends Factory
{
    protected $model = TiktokVideo::class;

    #[Override]
    public function definition(): array
    {
        $tiktokId = fake()->unique()->numerify('7##################');
        $username = fake()->userName();

        return [
            'is_active' => fake()->boolean(),
            'tiktok_id' => $tiktokId,
            'title' => fake()->sentence(4),
            'description' => fake()->text(150),
            'duration' => fake()->numberBetween(8, 180),
            'width' => 1080,
            'height' => 1920,
            'cover' => static fn (array $attributes): string|false => Storage::putFileAs(
                config()->string('laravel-tiktok.cover_directory'),
                fake()->localImage(ratio: '9:16'),
                (is_string($attributes['tiktok_id']) ? $attributes['tiktok_id'] : $tiktokId) . '.jpg',
            ),
            'share_url' => "https://www.tiktok.com/@{$username}/video/{$tiktokId}",
            'embed_link' => "https://www.tiktok.com/player/v1/{$tiktokId}",
            'view_count' => fake()->numberBetween(100, 2_000_000),
            'like_count' => fake()->numberBetween(10, 200_000),
            'comment_count' => fake()->numberBetween(0, 5_000),
            'share_count' => fake()->numberBetween(0, 10_000),
            'published_at' => fake()->dateTimeBetween(now()->subMonths(6), now()),
        ];
    }

    public function active(): self
    {
        return $this->state(fn (): array => [
            'is_active' => true,
        ]);
    }

    public function inactive(): self
    {
        return $this->state(fn (): array => [
            'is_active' => false,
        ]);
    }

    public function withoutCover(): self
    {
        return $this->state(fn (): array => [
            'cover' => null,
        ]);
    }
}
