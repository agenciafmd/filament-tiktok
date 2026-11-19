<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Database\Factories;

use Agenciafmd\Tiktok\Models\TiktokCredential;
use Illuminate\Database\Eloquent\Factories\Factory;
use Override;

/**
 * @extends Factory<TiktokCredential>
 */
final class TiktokCredentialFactory extends Factory
{
    protected $model = TiktokCredential::class;

    #[Override]
    public function definition(): array
    {
        return [
            'client_key' => fake()->regexify('aw[a-z0-9]{14}'),
            'client_secret' => fake()->regexify('[A-Za-z0-9]{32}'),
        ];
    }
}
