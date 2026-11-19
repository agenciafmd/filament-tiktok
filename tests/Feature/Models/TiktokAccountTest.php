<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Models;

use Agenciafmd\Tiktok\Database\Factories\TiktokAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

it('stores the tokens encrypted', function (): void {
    $account = TiktokAccountFactory::new()->create([
        'access_token' => 'act.plain-access-token',
        'refresh_token' => 'rft.plain-refresh-token',
    ]);

    $row = DB::table('tiktok_accounts')->where('id', $account->getKey())->first();

    expect($row?->access_token)->not->toContain('plain-access-token')
        ->and($row?->refresh_token)->not->toContain('plain-refresh-token')
        ->and($account->fresh()?->access_token)->toBe('act.plain-access-token');
});

it('hides the tokens when serialized', function (): void {
    $account = TiktokAccountFactory::new()->create();

    expect($account->toArray())->not->toHaveKeys(['access_token', 'refresh_token']);
});
