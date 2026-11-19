<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Resources\TiktokVideos\Pages;

use Agenciafmd\Admix\Database\Factories\RoleFactory;
use Agenciafmd\Admix\Database\Factories\UserFactory;
use Agenciafmd\Admix\Models\User;
use Agenciafmd\Admix\Permissions\PermissionRegistry;
use Agenciafmd\Tiktok\Database\Factories\TiktokAccountFactory;
use Agenciafmd\Tiktok\Database\Factories\TiktokCredentialFactory;
use Agenciafmd\Tiktok\Database\Factories\TiktokVideoFactory;
use Agenciafmd\Tiktok\Models\TiktokAccount;
use Agenciafmd\Tiktok\Models\TiktokCredential;
use Agenciafmd\Tiktok\Models\TiktokVideo;
use Agenciafmd\Tiktok\Resources\TiktokVideos\Pages\ListTiktokVideos;
use Agenciafmd\Tiktok\Resources\TiktokVideos\TiktokVideoResource;
use Agenciafmd\Tiktok\Services\TiktokService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

beforeEach(function (): void {
    TiktokCredentialFactory::new()->create([
        'client_key' => 'client-key',
        'client_secret' => 'client-secret',
    ]);
});

/**
 * @param  list<string>|null  $abilities  null = administrador
 */
function actingAsTiktokUser(?array $abilities = null): User
{
    $role = $abilities === null
        ? null
        : RoleFactory::new()
            ->withPermissions(array_map(
                static fn (string $ability): string => PermissionRegistry::permissionKey(TiktokVideoResource::class, $ability),
                $abilities,
            ))
            ->create();

    $user = UserFactory::new()
        ->create(['role_id' => $role?->getKey()])
        ->fresh();

    assert($user instanceof User);

    actingAs($user, 'admix-web');

    return $user;
}

it('lists the synced videos without actions to create, edit or delete', function (): void {
    Storage::fake();
    actingAsTiktokUser();
    $videos = TiktokVideoFactory::new()->count(2)->create();

    get(TiktokVideoResource::getUrl('index'))->assertOk();

    Livewire::test(ListTiktokVideos::class)
        ->assertCanSeeTableRecords($videos)
        ->assertActionDoesNotExist('create')
        ->assertActionDoesNotExist(TestAction::make('edit')->table($videos->first()))
        ->assertActionDoesNotExist(TestAction::make('delete')->table($videos->first()));
});

it('adds the connect, sync and configure permissions to the group form', function (): void {
    $group = collect(resolve(PermissionRegistry::class)->groups())
        ->firstWhere('resource', TiktokVideoResource::class);

    expect($group['label'] ?? null)->toBe('Vídeos do TikTok')
        ->and($group['extra'] ?? null)->toBe([
            PermissionRegistry::permissionKey(TiktokVideoResource::class, 'connect') => 'conectar',
            PermissionRegistry::permissionKey(TiktokVideoResource::class, 'sync') => 'sincronizar',
            PermissionRegistry::permissionKey(TiktokVideoResource::class, 'configure') => 'configurar',
        ]);
});

it('hides a video from the site for users who can update', function (): void {
    Storage::fake();
    actingAsTiktokUser(['view', 'update']);
    $video = TiktokVideoFactory::new()->active()->create();

    Livewire::test(ListTiktokVideos::class)
        ->call('updateTableColumnState', 'is_active', (string) $video->getKey(), false);

    expect($video->fresh()?->is_active)->toBeFalse();
});

it('does not change the visibility without the update permission', function (): void {
    Storage::fake();
    actingAsTiktokUser(['view']);
    $video = TiktokVideoFactory::new()->active()->create();

    Livewire::test(ListTiktokVideos::class)
        ->call('updateTableColumnState', 'is_active', (string) $video->getKey(), false);

    expect($video->fresh()?->is_active)->toBeTrue();
});

it('offers only the connect action when no account is connected', function (): void {
    actingAsTiktokUser();

    Livewire::test(ListTiktokVideos::class)
        ->assertSee('Nenhuma conta do TikTok conectada')
        ->assertActionVisible('connect')
        ->assertActionHasLabel('connect', 'Conectar TikTok')
        ->assertActionHidden('sync')
        ->assertActionHidden('disconnect');
});

it('warns and offers the reconnection when the connection expires soon', function (): void {
    actingAsTiktokUser();
    TiktokAccountFactory::new()->create([
        'display_name' => 'Cliente',
        'username' => 'cliente',
        'refresh_token_expires_at' => now()->addDays(7),
    ]);

    Livewire::test(ListTiktokVideos::class)
        ->assertSee('A conexão com Cliente (@cliente) vai expirar em breve. Reconecte a conta.')
        ->assertActionHasLabel('connect', 'Reconectar TikTok')
        ->assertActionVisible('sync')
        ->assertActionVisible('disconnect');
});

it('hides the connection actions from users with only the view permission', function (): void {
    actingAsTiktokUser(['view']);
    TiktokAccountFactory::new()->create();

    Livewire::test(ListTiktokVideos::class)
        ->assertActionHidden('credentials')
        ->assertActionHidden('connect')
        ->assertActionHidden('sync')
        ->assertActionHidden('disconnect');
});

it('redirects to the TikTok authorization keeping the state in the session', function (): void {
    actingAsTiktokUser();

    $component = Livewire::test(ListTiktokVideos::class)
        ->callAction('connect');

    $state = session(TiktokService::STATE_SESSION_KEY);

    expect($state)->toBeString()->toHaveLength(40);

    $component->assertRedirectContains('https://www.tiktok.com/v2/auth/authorize/?client_key=client-key')
        ->assertRedirectContains('state=' . (is_string($state) ? $state : ''));
});

it('disables the connect action without the app credentials', function (): void {
    TiktokCredential::query()->delete();
    actingAsTiktokUser();

    Livewire::test(ListTiktokVideos::class)
        ->assertActionDisabled('connect');
});

it('syncs the videos and notifies the result', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => Http::response([
            'data' => [
                'videos' => [
                    [
                        'id' => '7300000000000000001',
                        'title' => 'Vídeo novo',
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
    actingAsTiktokUser();
    TiktokAccountFactory::new()->create();

    Livewire::test(ListTiktokVideos::class)
        ->callAction('sync')
        ->assertNotified('Vídeos do TikTok sincronizados.');

    expect(TiktokVideo::query()->sole()->title)->toBe('Vídeo novo');
});

it('notifies the error when the sync fails', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/video/list/*' => Http::response('', 503),
    ]);
    actingAsTiktokUser();
    TiktokAccountFactory::new()->create();

    Livewire::test(ListTiktokVideos::class)
        ->callAction('sync')
        ->assertNotified('A sincronização com o TikTok falhou.');
});

it('removes the account and the videos when disconnecting', function (): void {
    Storage::fake();
    Http::preventStrayRequests();
    Http::fake([
        'open.tiktokapis.com/v2/oauth/revoke/*' => Http::response(),
    ]);
    actingAsTiktokUser();
    TiktokAccountFactory::new()->create();
    TiktokVideoFactory::new()->create();

    Livewire::test(ListTiktokVideos::class)
        ->callAction('disconnect')
        ->assertNotified('Conta do TikTok desconectada.');

    expect(TiktokAccount::query()->count())->toBe(0)
        ->and(TiktokVideo::query()->count())->toBe(0);
});

it('fills the client key but never sends the client secret to the browser', function (): void {
    actingAsTiktokUser();

    Livewire::test(ListTiktokVideos::class)
        ->mountAction('credentials')
        ->assertSchemaStateSet([
            'client_key' => 'client-key',
            'client_secret' => null,
        ])
        ->assertMountedActionModalSee(route('filament.admix.tiktok.callback'))
        ->assertMountedActionModalDontSee('client-secret');
});

it('saves the client key keeping the stored secret when the field is left blank', function (): void {
    actingAsTiktokUser();

    Livewire::test(ListTiktokVideos::class)
        ->callAction('credentials', data: [
            'client_key' => 'aw-new-client-key',
            'client_secret' => '',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified('Credenciais do app do TikTok salvas.');

    $credential = TiktokCredential::query()->sole();

    expect($credential->client_key)->toBe('aw-new-client-key')
        ->and($credential->client_secret)->toBe('client-secret');
});

it('requires the client secret on the first save', function (): void {
    TiktokCredential::query()->delete();
    actingAsTiktokUser();

    Livewire::test(ListTiktokVideos::class)
        ->callAction('credentials', data: [
            'client_key' => 'aw-new-client-key',
            'client_secret' => '',
        ])
        ->assertHasFormErrors([
            'client_secret' => 'required',
        ]);

    expect(TiktokCredential::query()->count())->toBe(0);
});

it('gives the app credentials and the connection separate permissions', function (string $ability, string $visibleAction, string $hiddenAction): void {
    actingAsTiktokUser(['view', $ability]);

    Livewire::test(ListTiktokVideos::class)
        ->assertActionVisible($visibleAction)
        ->assertActionHidden($hiddenAction);
})->with([
    'configure' => ['configure', 'credentials', 'connect'],
    'connect' => ['connect', 'connect', 'credentials'],
]);
