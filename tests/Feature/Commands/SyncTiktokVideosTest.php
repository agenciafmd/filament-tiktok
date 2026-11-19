<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Commands;

use Agenciafmd\Tiktok\Database\Factories\TiktokAccountFactory;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

use function Pest\Laravel\artisan;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

it('finishes successfully without calling TikTok when no account is connected', function (): void {
    Http::preventStrayRequests();
    Http::fake();

    artisan('tiktok:sync')->assertExitCode(Command::SUCCESS);

    Http::assertNothingSent();
});

it('fails when TikTok answers with a server error', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => Http::response('', 500),
    ]);
    TiktokAccountFactory::new()->create();

    artisan('tiktok:sync')->assertExitCode(Command::FAILURE);
});
