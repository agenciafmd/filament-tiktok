<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Database\Factories;

use Agenciafmd\Tiktok\Models\TiktokAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Override;

/**
 * @extends Factory<TiktokAccount>
 */
final class TiktokAccountFactory extends Factory
{
    protected $model = TiktokAccount::class;

    #[Override]
    public function definition(): array
    {
        return [
            'open_id' => '-000' . Str::random(36),
            'display_name' => fake()->firstName() . ' ' . fake()->lastName(),
            'username' => fake()->userName(),
            'avatar_url' => null,
            'access_token' => 'act.' . Str::random(60),
            'access_token_expires_at' => now()->addHours(2),
            'refresh_token' => 'rft.' . Str::random(60),
            'refresh_token_expires_at' => now()->addDays(180),
            'scopes' => [
                'user.info.basic',
                'user.info.profile',
                'video.list',
            ],
            'needs_reconnection' => false,
            'last_synced_at' => null,
            'last_sync_error' => null,
        ];
    }

    public function expiredAccessToken(): self
    {
        return $this->state(fn (): array => [
            'access_token_expires_at' => now()->subMinute(),
        ]);
    }

    public function expiredRefreshToken(): self
    {
        return $this->state(fn (): array => [
            'access_token_expires_at' => now()->subDay(),
            'refresh_token_expires_at' => now()->subMinute(),
        ]);
    }

    public function needsReconnection(): self
    {
        return $this->state(fn (): array => [
            'needs_reconnection' => true,
        ]);
    }
}
