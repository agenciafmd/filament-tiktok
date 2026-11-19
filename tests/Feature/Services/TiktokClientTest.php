<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Services;

use Agenciafmd\Tiktok\Database\Factories\TiktokCredentialFactory;
use Agenciafmd\Tiktok\Exceptions\TiktokApiException;
use Agenciafmd\Tiktok\Models\TiktokCredential;
use Agenciafmd\Tiktok\Services\TiktokClient;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

beforeEach(function (): void {
    TiktokCredentialFactory::new()->create([
        'client_key' => 'client-key',
        'client_secret' => 'client-secret',
    ]);
});

it('builds the authorization url with the client key, scopes, redirect uri and state', function (): void {
    $url = TiktokClient::make()->authorizationUrl('state-value');

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://www.tiktok.com/v2/auth/authorize/?')
        ->and($query)->toBe([
            'client_key' => 'client-key',
            'scope' => 'user.info.basic,user.info.profile,video.list',
            'response_type' => 'code',
            'redirect_uri' => route('filament.admix.tiktok.callback'),
            'state' => 'state-value',
        ]);
});

it('requests the video list with the paging in the body and the fields in the query', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => Http::response([
            'data' => [
                'videos' => [
                    [
                        'id' => '7300000000000000001',
                        'title' => '',
                        'video_description' => 'Descrição',
                        'create_time' => 1763400000,
                    ],
                ],
                'cursor' => 1763300000000,
                'has_more' => true,
            ],
            'error' => [
                'code' => 'ok',
                'message' => '',
                'log_id' => 'log-id',
            ],
        ]),
    ]);

    $page = TiktokClient::make()->listVideos('act.access-token', 50, 1763400000000);

    expect($page['videos'][0]['id'])->toBe('7300000000000000001')
        ->and($page['videos'][0]['title'])->toBeNull()
        ->and($page['videos'][0]['description'])->toBe('Descrição')
        ->and($page['cursor'])->toBe(1763300000000)
        ->and($page['has_more'])->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_starts_with($request->url(), 'https://open.tiktokapis.com/v2/video/list/?fields=id%2Ctitle%2Cvideo_description')
        && $request->data() === ['max_count' => 20, 'cursor' => 1763400000000]
        && $request->header('Authorization') === ['Bearer act.access-token']);
});

it('turns a TikTok error into an exception with its code', function (PromiseInterface $response, string $errorCode, string $message): void {
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/*' => $response,
    ]);

    expect(function (): void {
        TiktokClient::make()->refreshToken('rft.refresh-token');
    })->toThrow(fn (TiktokApiException $exception): bool => $exception->errorCode === $errorCode
        && $exception->getMessage() === $message);
})->with([
    'oauth error' => [
        fn (): PromiseInterface => Http::response([
            'error' => 'invalid_grant',
            'error_description' => 'Refresh token is invalid or expired.',
            'log_id' => 'log-id',
        ]),
        'invalid_grant',
        'Refresh token is invalid or expired.',
    ],
    'api error' => [
        fn (): PromiseInterface => Http::response([
            'error' => [
                'code' => 'rate_limit_exceeded',
                'message' => 'Rate limit exceeded.',
                'log_id' => 'log-id',
            ],
        ], 429),
        'rate_limit_exceeded',
        'Rate limit exceeded.',
    ],
    'http error without body' => [
        fn (): PromiseInterface => Http::response('', 502),
        'http_502',
        'O TikTok respondeu com o status HTTP 502.',
    ],
]);

it('does not expose the tokens or the client secret in the error message', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/*' => Http::response('', 500),
    ]);

    expect(function (): void {
        TiktokClient::make()->refreshToken('rft.secret-refresh-token');
    })->toThrow(fn (TiktokApiException $exception): bool => ! str_contains($exception->getMessage(), 'secret-refresh-token')
        && ! str_contains($exception->getMessage(), 'client-secret'));
});

it('does not call TikTok without the app credentials', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    TiktokCredential::query()->delete();

    expect(TiktokClient::make()->hasCredentials())->toBeFalse()
        ->and(function (): void {
            TiktokClient::make()->refreshToken('rft.refresh-token');
        })->toThrow(fn (TiktokApiException $exception): bool => $exception->errorCode === 'missing_credentials');

    Http::assertNothingSent();
});

it('identifies the cover format from its contents', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'p16-sign.tiktokcdn.com/image' => Http::response((string) file_get_contents(fake()->localImage(ratio: '9:16')), 200, [
            'Content-Type' => 'application/octet-stream',
        ]),
        'p16-sign.tiktokcdn.com/page' => Http::response('<html></html>', 200, [
            'Content-Type' => 'image/jpeg',
        ]),
    ]);

    expect(TiktokClient::make()->downloadCover('https://p16-sign.tiktokcdn.com/image')['extension'] ?? null)->toBe('jpg')
        ->and(TiktokClient::make()->downloadCover('https://p16-sign.tiktokcdn.com/page'))->toBeNull();
});
