<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Services;

use Agenciafmd\Tiktok\Database\Factories\TiktokAccountFactory;
use Agenciafmd\Tiktok\Database\Factories\TiktokCredentialFactory;
use Agenciafmd\Tiktok\Database\Factories\TiktokVideoFactory;
use Agenciafmd\Tiktok\Exceptions\TiktokApiException;
use Agenciafmd\Tiktok\Models\TiktokAccount;
use Agenciafmd\Tiktok\Models\TiktokCredential;
use Agenciafmd\Tiktok\Models\TiktokVideo;
use Agenciafmd\Tiktok\Services\TiktokService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

use function Pest\Laravel\freezeSecond;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

beforeEach(function (): void {
    TiktokCredentialFactory::new()->create([
        'client_key' => 'client-key',
        'client_secret' => 'client-secret',
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function videoPayload(string $id, array $overrides = []): array
{
    return [
        'id' => $id,
        'title' => "Vídeo {$id}",
        'video_description' => "Descrição do vídeo {$id}",
        'duration' => 30,
        'width' => 1080,
        'height' => 1920,
        'cover_image_url' => "https://p16-sign.tiktokcdn.com/cover/{$id}.image",
        'share_url' => "https://www.tiktok.com/@cliente/video/{$id}",
        'embed_link' => "https://www.tiktok.com/player/v1/{$id}",
        'create_time' => 1763400000,
        'view_count' => 1000,
        'like_count' => 100,
        'comment_count' => 10,
        'share_count' => 5,
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $videos
 * @return array<string, mixed>
 */
function videoListBody(array $videos, bool $hasMore = false, int $cursor = 0): array
{
    return [
        'data' => [
            'videos' => $videos,
            'cursor' => $cursor,
            'has_more' => $hasMore,
        ],
        'error' => [
            'code' => 'ok',
            'message' => '',
            'log_id' => 'log-id',
        ],
    ];
}

/**
 * @param  list<array<string, mixed>>  $videos
 */
function videoListResponse(array $videos): PromiseInterface
{
    return Http::response(videoListBody($videos));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function tokenResponse(array $overrides = []): PromiseInterface
{
    return Http::response([
        'open_id' => 'open-id-1',
        'scope' => 'user.info.basic,user.info.profile,video.list',
        'access_token' => 'act.new-access-token',
        'expires_in' => 7200,
        'refresh_token' => 'rft.new-refresh-token',
        'refresh_expires_in' => 15552000,
        'token_type' => 'Bearer',
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $user
 */
function userInfoResponse(array $user = []): PromiseInterface
{
    return Http::response([
        'data' => [
            'user' => [
                'open_id' => 'open-id-1',
                'display_name' => 'Cliente',
                'username' => 'cliente',
                'avatar_url' => 'https://p16-sign.tiktokcdn.com/avatar.jpeg',
                ...$user,
            ],
        ],
        'error' => [
            'code' => 'ok',
            'message' => '',
            'log_id' => 'log-id',
        ],
    ]);
}

function coverResponse(): PromiseInterface
{
    return Http::response((string) file_get_contents(fake()->localImage(ratio: '9:16')), 200, [
        'Content-Type' => 'image/jpeg',
    ]);
}

function tokenErrorResponse(): PromiseInterface
{
    return Http::response([
        'error' => [
            'code' => 'access_token_invalid',
            'message' => 'Access token is invalid, please refresh token and retry',
            'log_id' => 'log-id',
        ],
    ], 401);
}

it('stores the authorized account with its tokens and profile', function (): void {
    freezeSecond();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/*' => tokenResponse(),
        'open.tiktokapis.com/v2/user/info/*' => userInfoResponse(),
    ]);

    TiktokService::make()->connect('authorization-code');

    $account = TiktokAccount::query()->sole();

    expect($account->open_id)->toBe('open-id-1')
        ->and($account->display_name)->toBe('Cliente')
        ->and($account->username)->toBe('cliente')
        ->and($account->access_token)->toBe('act.new-access-token')
        ->and($account->refresh_token)->toBe('rft.new-refresh-token')
        ->and($account->access_token_expires_at->equalTo(now()->addSeconds(7200)))->toBeTrue()
        ->and($account->refresh_token_expires_at->equalTo(now()->addSeconds(15552000)))->toBeTrue()
        ->and($account->scopes)->toBe(['user.info.basic', 'user.info.profile', 'video.list']);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v2/oauth/token/')
        && $request['client_key'] === 'client-key'
        && $request['client_secret'] === 'client-secret'
        && $request['grant_type'] === 'authorization_code'
        && $request['code'] === 'authorization-code'
        && $request['redirect_uri'] === route('filament.admix.tiktok.callback'));
});

it('does not request the username without the profile scope', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/*' => tokenResponse(['scope' => 'user.info.basic,video.list']),
        'open.tiktokapis.com/v2/user/info/*' => userInfoResponse(['username' => null]),
    ]);

    TiktokService::make()->connect('authorization-code');

    expect(TiktokAccount::query()->sole()->username)->toBeNull();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v2/user/info/')
        && str_contains($request->url(), 'fields=open_id%2Cdisplay_name%2Cavatar_url')
        && ! str_contains($request->url(), 'username'));
});

it('keeps the videos and their visibility when the same account reconnects', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/*' => tokenResponse(),
        'open.tiktokapis.com/v2/user/info/*' => userInfoResponse(),
    ]);
    TiktokAccountFactory::new()->needsReconnection()->create(['open_id' => 'open-id-1']);
    $hiddenVideo = TiktokVideoFactory::new()->inactive()->create();

    TiktokService::make()->connect('authorization-code');

    expect(TiktokAccount::query()->sole()->needs_reconnection)->toBeFalse()
        ->and($hiddenVideo->fresh()?->is_active)->toBeFalse();
});

it('replaces the previous account and removes its videos and covers', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/*' => tokenResponse(['open_id' => 'open-id-2']),
        'open.tiktokapis.com/v2/user/info/*' => userInfoResponse(['open_id' => 'open-id-2']),
    ]);
    TiktokAccountFactory::new()->create(['open_id' => 'open-id-1']);
    $video = TiktokVideoFactory::new()->create();

    TiktokService::make()->connect('authorization-code');

    expect(TiktokAccount::query()->pluck('open_id')->all())->toBe(['open-id-2'])
        ->and(TiktokVideo::query()->count())->toBe(0);

    Storage::assertMissing((string) $video->cover);
});

it('renews the access token that expires in less than five minutes and stores the rotated refresh token', function (): void {
    freezeSecond();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/*' => tokenResponse(['expires_in' => 3600, 'refresh_expires_in' => 86400]),
    ]);
    $account = TiktokAccountFactory::new()->create([
        'access_token_expires_at' => now()->addMinutes(4),
        'refresh_token' => 'rft.old-refresh-token',
    ]);

    $accessToken = TiktokService::make()->freshAccessToken($account);

    $account->refresh();

    expect($accessToken)->toBe('act.new-access-token')
        ->and($account->refresh_token)->toBe('rft.new-refresh-token')
        ->and($account->access_token_expires_at->equalTo(now()->addSeconds(3600)))->toBeTrue()
        ->and($account->refresh_token_expires_at->equalTo(now()->addSeconds(86400)))->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'rft.old-refresh-token');
});

it('does not renew an access token that is still valid', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    $account = TiktokAccountFactory::new()->create(['access_token' => 'act.valid-access-token']);

    expect(TiktokService::make()->freshAccessToken($account))->toBe('act.valid-access-token');

    Http::assertNothingSent();
});

it('reuses the token renewed by another process without calling TikTok', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    $staleAccount = TiktokAccountFactory::new()->expiredAccessToken()->create();
    TiktokAccount::query()->whereKey($staleAccount->getKey())->sole()->update([
        'access_token' => 'act.renewed-elsewhere',
        'access_token_expires_at' => now()->addHours(2),
    ]);

    expect(TiktokService::make()->freshAccessToken($staleAccount))->toBe('act.renewed-elsewhere');

    Http::assertNothingSent();
});

it('stores the public videos with every field and a local cover', function (): void {
    freezeSecond();
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => videoListResponse([videoPayload('7300000000000000001')]),
        'p16-sign.tiktokcdn.com/*' => coverResponse(),
    ]);
    TiktokAccountFactory::new()->create();

    TiktokService::make()->sync();

    $video = TiktokVideo::query()->sole();

    expect($video->only([
        'is_active',
        'tiktok_id',
        'title',
        'description',
        'duration',
        'width',
        'height',
        'cover',
        'share_url',
        'embed_link',
        'view_count',
        'like_count',
        'comment_count',
        'share_count',
    ]))->toBe([
        'is_active' => true,
        'tiktok_id' => '7300000000000000001',
        'title' => 'Vídeo 7300000000000000001',
        'description' => 'Descrição do vídeo 7300000000000000001',
        'duration' => 30,
        'width' => 1080,
        'height' => 1920,
        'cover' => 'tiktok/7300000000000000001.jpg',
        'share_url' => 'https://www.tiktok.com/@cliente/video/7300000000000000001',
        'embed_link' => 'https://www.tiktok.com/player/v1/7300000000000000001',
        'view_count' => 1000,
        'like_count' => 100,
        'comment_count' => 10,
        'share_count' => 5,
    ])
        ->and($video->published_at?->getTimestamp())->toBe(1763400000)
        ->and(TiktokAccount::query()->sole()->last_synced_at?->equalTo(now()))->toBeTrue();

    Storage::assertExists('tiktok/7300000000000000001.jpg');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v2/video/list/')
        && str_contains($request->url(), 'fields=')
        && $request['max_count'] === 20
        && $request->hasHeader('Authorization'));
});

it('updates the metrics of a stored video and keeps it hidden', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => videoListResponse([videoPayload('7300000000000000001', ['view_count' => 5000])]),
    ]);
    TiktokAccountFactory::new()->create();
    $video = TiktokVideoFactory::new()->inactive()->create([
        'tiktok_id' => '7300000000000000001',
        'view_count' => 1000,
    ]);

    TiktokService::make()->sync();

    expect($video->fresh()?->view_count)->toBe(5000)
        ->and($video->fresh()?->is_active)->toBeFalse();
});

it('removes the videos that are no longer returned along with their covers', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => videoListResponse([videoPayload('7300000000000000001')]),
    ]);
    TiktokAccountFactory::new()->create();
    TiktokVideoFactory::new()->create(['tiktok_id' => '7300000000000000001']);
    $removedVideo = TiktokVideoFactory::new()->create(['tiktok_id' => '7300000000000000002']);

    TiktokService::make()->sync();

    expect(TiktokVideo::query()->pluck('tiktok_id')->all())->toBe(['7300000000000000001']);

    Storage::assertMissing((string) $removedVideo->cover);
});

it('pages through the videos until the configured limit', function (): void {
    config(['laravel-tiktok.max_videos' => 3]);
    Storage::fake();
    Http::preventStrayRequests();
    Http::fakeSequence('open.tiktokapis.com/v2/video/list/*')
        ->push(videoListBody([videoPayload('7300000000000000004'), videoPayload('7300000000000000003')], hasMore: true, cursor: 1763300000000))
        ->push(videoListBody([videoPayload('7300000000000000002'), videoPayload('7300000000000000001')], hasMore: true, cursor: 1763200000000));
    Http::fake([
        'p16-sign.tiktokcdn.com/*' => coverResponse(),
    ]);
    TiktokAccountFactory::new()->create();

    TiktokService::make()->sync();

    expect(TiktokVideo::query()->orderBy('tiktok_id')->pluck('tiktok_id')->all())
        ->toBe(['7300000000000000002', '7300000000000000003', '7300000000000000004']);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v2/video/list/')
        && $request['max_count'] === 1
        && $request['cursor'] === 1763300000000);
});

it('stores the video without a cover when the download fails and retries on the next sync', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => videoListResponse([videoPayload('7300000000000000001')]),
        'p16-sign.tiktokcdn.com/*' => Http::sequence()
            ->push('', 404)
            ->pushResponse(coverResponse()),
    ]);
    TiktokAccountFactory::new()->create();

    TiktokService::make()->sync();

    expect(TiktokVideo::query()->sole()->cover)->toBeNull();

    TiktokService::make()->sync();

    expect(TiktokVideo::query()->sole()->cover)->toBe('tiktok/7300000000000000001.jpg');
});

it('keeps the videos untouched and records the error when TikTok fails', function (): void {
    Storage::fake();
    Log::spy();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => Http::response([
            'error' => [
                'code' => 'internal_error',
                'message' => 'Something went wrong',
                'log_id' => 'log-id',
            ],
        ], 500),
    ]);
    $account = TiktokAccountFactory::new()->create(['access_token' => 'act.secret-access-token']);
    $video = TiktokVideoFactory::new()->create(['title' => 'Vídeo atual']);

    expect(function (): void {
        TiktokService::make()->sync();
    })->toThrow(TiktokApiException::class, 'Something went wrong')
        ->and($video->fresh()?->title)->toBe('Vídeo atual')
        ->and($account->fresh()?->last_sync_error)->toBe('Something went wrong')
        ->and($account->fresh()?->needs_reconnection)->toBeFalse();

    Storage::assertExists((string) $video->cover);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), 'secret-access-token'))
        ->once();
});

it('marks the account for reconnection when TikTok rejects the token', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => tokenErrorResponse(),
    ]);
    $account = TiktokAccountFactory::new()->create();

    expect(function (): void {
        TiktokService::make()->sync();
    })->toThrow(TiktokApiException::class)
        ->and($account->fresh()?->needs_reconnection)->toBeTrue();
});

it('does not call TikTok when the refresh token expired', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    $account = TiktokAccountFactory::new()->expiredRefreshToken()->create();

    expect(function (): void {
        TiktokService::make()->sync();
    })->toThrow(TiktokApiException::class)
        ->and($account->fresh()?->needs_reconnection)->toBeTrue();

    Http::assertNothingSent();
});

it('clears the last error after a successful sync', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => videoListResponse([]),
    ]);
    $account = TiktokAccountFactory::new()->create(['last_sync_error' => 'Something went wrong']);

    TiktokService::make()->sync();

    expect($account->fresh()?->last_sync_error)->toBeNull();
});

it('revokes the token and removes the account, videos and covers', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/revoke/*' => Http::response(),
    ]);
    TiktokAccountFactory::new()->create(['access_token' => 'act.access-token']);
    $video = TiktokVideoFactory::new()->create();

    TiktokService::make()->disconnect();

    expect(TiktokAccount::query()->count())->toBe(0)
        ->and(TiktokVideo::query()->count())->toBe(0);

    Storage::assertMissing((string) $video->cover);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v2/oauth/revoke/')
        && $request['token'] === 'act.access-token');
});

it('removes the local data even when the revocation fails', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/revoke/*' => Http::response([
            'error' => 'invalid_request',
            'error_description' => 'The request parameters are malformed.',
        ], 400),
    ]);
    TiktokAccountFactory::new()->create();
    TiktokVideoFactory::new()->create();

    TiktokService::make()->disconnect();

    expect(TiktokAccount::query()->count())->toBe(0)
        ->and(TiktokVideo::query()->count())->toBe(0);
});

it('reports the connection status', function (?TiktokAccountFactory $factory, bool $needsReconnection, bool $expiresSoon): void {
    freezeSecond();
    $factory?->create();

    $status = TiktokService::make()->connectionStatus();

    expect($status['account'] === null)->toBe(! $factory instanceof TiktokAccountFactory)
        ->and($status['needs_reconnection'])->toBe($needsReconnection)
        ->and($status['expires_soon'])->toBe($expiresSoon);
})->with([
    'no account' => [null, false, false],
    'healthy' => [fn (): TiktokAccountFactory => TiktokAccountFactory::new()->state(['refresh_token_expires_at' => now()->addDays(15)]), false, false],
    'expiring in 14 days' => [fn (): TiktokAccountFactory => TiktokAccountFactory::new()->state(['refresh_token_expires_at' => now()->addDays(14)]), false, true],
    'flagged for reconnection' => [fn (): TiktokAccountFactory => TiktokAccountFactory::new()->needsReconnection(), true, false],
    'refresh token expired' => [fn (): TiktokAccountFactory => TiktokAccountFactory::new()->expiredRefreshToken(), true, true],
]);

it('creates the app credentials on the first save', function (): void {
    TiktokCredential::query()->delete();

    TiktokService::make()->saveCredentials(' aw-new-client-key ', ' new-client-secret ');

    $credential = TiktokCredential::query()->sole();

    expect($credential->client_key)->toBe('aw-new-client-key')
        ->and($credential->client_secret)->toBe('new-client-secret');
});

it('keeps the stored client secret when none is given', function (?string $clientSecret): void {
    TiktokService::make()->saveCredentials('client-key', $clientSecret);

    expect(TiktokCredential::query()->sole()->client_secret)->toBe('client-secret');
})->with([
    'null' => [null],
    'blank' => ['  '],
]);

it('keeps the connection when only the client secret changes', function (): void {
    $account = TiktokAccountFactory::new()->create();

    TiktokService::make()->saveCredentials('client-key', 'rotated-client-secret');

    expect(TiktokCredential::query()->sole()->client_secret)->toBe('rotated-client-secret')
        ->and($account->fresh()?->needs_reconnection)->toBeFalse();
});

it('marks the account for reconnection when the client key changes', function (): void {
    $account = TiktokAccountFactory::new()->create();

    TiktokService::make()->saveCredentials('other-client-key', null);

    expect(TiktokCredential::query()->sole()->client_key)->toBe('other-client-key')
        ->and($account->fresh()?->needs_reconnection)->toBeTrue();
});
