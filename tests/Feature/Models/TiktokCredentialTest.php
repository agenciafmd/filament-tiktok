<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Models;

use Agenciafmd\Tiktok\Database\Factories\TiktokCredentialFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

it('stores the client secret encrypted', function (): void {
    $credential = TiktokCredentialFactory::new()->create([
        'client_secret' => 'plain-client-secret',
    ]);

    $row = DB::table('tiktok_credentials')->where('id', $credential->getKey())->first();

    expect($row?->client_secret)->not->toContain('plain-client-secret')
        ->and($credential->fresh()?->client_secret)->toBe('plain-client-secret');
});

it('hides the client secret when serialized', function (): void {
    $credential = TiktokCredentialFactory::new()->create();

    expect($credential->toArray())->toHaveKey('client_key')
        ->not->toHaveKey('client_secret');
});
