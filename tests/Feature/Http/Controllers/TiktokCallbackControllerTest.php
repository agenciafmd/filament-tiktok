<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Http\Controllers;

use Agenciafmd\Admix\Database\Factories\RoleFactory;
use Agenciafmd\Admix\Database\Factories\UserFactory;
use Agenciafmd\Admix\Models\User;
use Agenciafmd\Admix\Permissions\PermissionRegistry;
use Agenciafmd\Tiktok\Database\Factories\TiktokCredentialFactory;
use Agenciafmd\Tiktok\Models\TiktokAccount;
use Agenciafmd\Tiktok\Models\TiktokVideo;
use Agenciafmd\Tiktok\Resources\TiktokVideos\TiktokVideoResource;
use Agenciafmd\Tiktok\Services\TiktokService;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withSession;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

beforeEach(function (): void {
    TiktokCredentialFactory::new()->create([
        'client_key' => 'client-key',
        'client_secret' => 'client-secret',
    ]);
});

/**
 * @param  list<string>|null  $permissions  null = administrador
 */
function actingAsCallbackUser(?array $permissions = null): void
{
    $role = $permissions === null
        ? null
        : RoleFactory::new()->withPermissions($permissions)->create();

    $user = UserFactory::new()
        ->create(['role_id' => $role?->getKey()])
        ->fresh();

    assert($user instanceof User);

    actingAs($user, 'admix-web');
}

/**
 * @param  array<string, string>  $query
 */
function callbackUrl(array $query): string
{
    return route('filament.admix.tiktok.callback', $query);
}

it('redirects guests to the login page', function (): void {
    Http::preventStrayRequests();
    Http::fake();

    withSession([TiktokService::STATE_SESSION_KEY => 'state-value'])
        ->get(callbackUrl(['state' => 'state-value', 'code' => 'authorization-code']))
        ->assertRedirect(route('filament.admix.auth.login'));

    Http::assertNothingSent();
});

it('forbids users without the connect permission', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    actingAsCallbackUser([PermissionRegistry::permissionKey(TiktokVideoResource::class, 'view')]);

    withSession([TiktokService::STATE_SESSION_KEY => 'state-value'])
        ->get(callbackUrl(['state' => 'state-value', 'code' => 'authorization-code']))
        ->assertForbidden();

    Http::assertNothingSent();
});

it('rejects a state that does not match the session', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    actingAsCallbackUser();

    withSession([TiktokService::STATE_SESSION_KEY => 'state-value'])
        ->get(callbackUrl(['state' => 'other-state', 'code' => 'authorization-code']))
        ->assertForbidden();

    expect(TiktokAccount::query()->count())->toBe(0);

    Http::assertNothingSent();
});

it('consumes the state so it cannot be reused', function (): void {
    actingAsCallbackUser();

    withSession([TiktokService::STATE_SESSION_KEY => 'state-value'])
        ->get(callbackUrl(['state' => 'state-value', 'error' => 'access_denied']))
        ->assertRedirect(TiktokVideoResource::getUrl('index'));

    expect(session()->has(TiktokService::STATE_SESSION_KEY))->toBeFalse();

    get(callbackUrl(['state' => 'state-value', 'code' => 'authorization-code']))
        ->assertForbidden();
});

it('does not store anything when the client denies the authorization', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    actingAsCallbackUser();

    withSession([TiktokService::STATE_SESSION_KEY => 'state-value'])
        ->get(callbackUrl(['state' => 'state-value', 'error' => 'access_denied']))
        ->assertRedirect(TiktokVideoResource::getUrl('index'));

    expect(TiktokAccount::query()->count())->toBe(0);

    Notification::assertNotified('A conta do TikTok não foi conectada.');
    Http::assertNothingSent();
});

it('connects the account and syncs the videos', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/token/*' => Http::response([
            'open_id' => 'open-id-1',
            'scope' => 'user.info.basic,video.list',
            'access_token' => 'act.access-token',
            'expires_in' => 7200,
            'refresh_token' => 'rft.refresh-token',
            'refresh_expires_in' => 15552000,
            'token_type' => 'Bearer',
        ]),
        'open.tiktokapis.com/v2/user/info/*' => Http::response([
            'data' => [
                'user' => [
                    'open_id' => 'open-id-1',
                    'display_name' => 'Cliente',
                ],
            ],
            'error' => [
                'code' => 'ok',
                'message' => '',
                'log_id' => 'log-id',
            ],
        ]),
        'open.tiktokapis.com/v2/video/list/*' => Http::response([
            'data' => [
                'videos' => [
                    [
                        'id' => '7300000000000000001',
                        'title' => 'Vídeo',
                    ],
                ],
                'cursor' => 0,
                'has_more' => false,
            ],
            'error' => [
                'code' => 'ok',
                'message' => '',
                'log_id' => 'log-id',
            ],
        ]),
    ]);
    actingAsCallbackUser();

    withSession([TiktokService::STATE_SESSION_KEY => 'state-value'])
        ->get(callbackUrl(['state' => 'state-value', 'code' => 'authorization-code']))
        ->assertRedirect(TiktokVideoResource::getUrl('index'));

    expect(TiktokAccount::query()->sole()->display_name)->toBe('Cliente')
        ->and(TiktokVideo::query()->sole()->tiktok_id)->toBe('7300000000000000001');

    Notification::assertNotified('Conta do TikTok Cliente conectada.');
});
