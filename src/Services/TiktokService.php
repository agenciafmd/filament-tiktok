<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Services;

use Agenciafmd\Tiktok\Exceptions\TiktokApiException;
use Agenciafmd\Tiktok\Models\TiktokAccount;
use Agenciafmd\Tiktok\Models\TiktokCredential;
use Agenciafmd\Tiktok\Models\TiktokVideo;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Regras da integração: conexão da conta, renovação de tokens e sync dos vídeos.
 *
 * @phpstan-import-type TiktokToken from TiktokClient
 * @phpstan-import-type TiktokVideoData from TiktokClient
 *
 * @phpstan-type TiktokConnectionStatus array{account: TiktokAccount|null, needs_reconnection: bool, expires_soon: bool}
 */
final readonly class TiktokService
{
    public const string STATE_SESSION_KEY = 'tiktok.oauth_state';

    private const string REFRESH_LOCK = 'laravel-tiktok:refresh';

    public function __construct(private TiktokClient $client) {}

    public static function make(): static
    {
        return resolve(self::class);
    }

    public function hasCredentials(): bool
    {
        return $this->client->hasCredentials();
    }

    public function credential(): ?TiktokCredential
    {
        return $this->client->credential();
    }

    /**
     * Grava as credenciais do app. Um `client_secret` vazio mantém o atual.
     *
     * Trocar o `client_key` marca a conta conectada para reconexão, porque os tokens dela pertencem ao app anterior.
     */
    public function saveCredentials(string $clientKey, ?string $clientSecret): TiktokCredential
    {
        $clientKey = mb_trim($clientKey);
        $clientSecret = mb_trim((string) $clientSecret);

        return DB::transaction(function () use ($clientKey, $clientSecret): TiktokCredential {
            $credential = $this->credential() ?? new TiktokCredential();
            $clientKeyChanged = $credential->exists && $credential->client_key !== $clientKey;

            $credential->client_key = $clientKey;

            if ($clientSecret !== '') {
                $credential->client_secret = $clientSecret;
            }

            $credential->save();

            if ($clientKeyChanged) {
                TiktokAccount::query()->update([
                    'needs_reconnection' => true,
                ]);
            }

            return $credential;
        });
    }

    public function account(): ?TiktokAccount
    {
        return TiktokAccount::query()
            ->latest('id')
            ->first();
    }

    /**
     * Gera o `state` de uso único, guarda na sessão e devolve a URL de autorização do TikTok.
     */
    public function authorizationUrl(): string
    {
        $state = Str::random(40);

        session()->put(self::STATE_SESSION_KEY, $state);

        return $this->client->authorizationUrl($state);
    }

    /**
     * Troca o `code` pelos tokens e grava a conta. Uma conta diferente da atual substitui a anterior e apaga os vídeos dela.
     */
    public function connect(string $code): TiktokAccount
    {
        $token = $this->client->exchangeCode($code);
        $scopes = $this->parseScopes($token['scope']);
        $user = $this->client->userInfo($token['access_token'], in_array('user.info.profile', $scopes, true));

        return DB::transaction(function () use ($token, $user): TiktokAccount {
            $currentAccount = $this->account();

            if ($currentAccount instanceof TiktokAccount && $currentAccount->open_id !== $token['open_id']) {
                $this->purge();
            }

            return TiktokAccount::query()->updateOrCreate([
                'open_id' => $token['open_id'],
            ], [
                ...$this->tokenAttributes($token),
                'display_name' => $user['display_name'] !== '' ? $user['display_name'] : ($user['username'] ?? $token['open_id']),
                'username' => $user['username'],
                'avatar_url' => $user['avatar_url'],
                'needs_reconnection' => false,
                'last_sync_error' => null,
            ]);
        });
    }

    /**
     * Devolve um access token válido, renovando-o quando expira em menos de 5 minutos.
     *
     * A renovação roda com lock e relê a conta, porque o TikTok rotaciona o refresh token: duas renovações
     * simultâneas deixariam gravado um refresh token já invalidado.
     */
    public function freshAccessToken(TiktokAccount $account): string
    {
        if (! $account->accessTokenExpiresSoon()) {
            return $account->access_token;
        }

        $lock = cache()->lock(self::REFRESH_LOCK, 30);

        try {
            $lock->block(10);

            $account->refresh();

            if ($account->accessTokenExpiresSoon()) {
                $account->update($this->tokenAttributes($this->client->refreshToken($account->refresh_token)));
            }

            return $account->access_token;
        } catch (LockTimeoutException $lockTimeoutException) {
            throw new TiktokApiException('refresh_lock_timeout', __('Could not renew the TikTok token. Try again in a few minutes.'), previous: $lockTimeoutException);
        } finally {
            $lock->release();
        }
    }

    /**
     * Espelha no banco os vídeos públicos mais recentes da conta conectada.
     *
     * Sem conta conectada, não faz nada. Em caso de falha, nenhum vídeo é alterado, o erro fica gravado na conta e a
     * exceção é relançada.
     *
     * @throws TiktokApiException
     */
    public function sync(): void
    {
        $account = $this->account();

        if (! $account instanceof TiktokAccount) {
            return;
        }

        try {
            if ($account->needs_reconnection || $account->hasExpiredRefreshToken()) {
                throw new TiktokApiException('reconnection_required', __('The TikTok connection expired. Reconnect the account.'));
            }

            $videos = $this->fetchVideos($this->freshAccessToken($account));
        } catch (TiktokApiException $tiktokApiException) {
            $this->recordFailure($account, $tiktokApiException);

            throw $tiktokApiException;
        }

        $this->mirror($videos);

        $account->update([
            'last_synced_at' => now(),
            'last_sync_error' => null,
        ]);
    }

    /**
     * Revoga o token no TikTok (ignorando falhas) e apaga a conta, os vídeos e as capas.
     */
    public function disconnect(): void
    {
        $account = $this->account();

        if ($account instanceof TiktokAccount) {
            try {
                $this->client->revoke($account->access_token);
            } catch (TiktokApiException $exception) {
                logger()->warning('TikTok token revocation failed.', [
                    'code' => $exception->errorCode,
                    'log_id' => $exception->logId,
                ]);
            }
        }

        $this->purge();
    }

    /**
     * @return TiktokConnectionStatus
     */
    public function connectionStatus(): array
    {
        $account = $this->account();

        if (! $account instanceof TiktokAccount) {
            return [
                'account' => null,
                'needs_reconnection' => false,
                'expires_soon' => false,
            ];
        }

        $warningDays = config()->integer('laravel-tiktok.expiration_warning_days', 14);

        return [
            'account' => $account,
            'needs_reconnection' => $account->needs_reconnection || $account->hasExpiredRefreshToken(),
            'expires_soon' => $account->refresh_token_expires_at->lessThanOrEqualTo(now()->addDays($warningDays)),
        ];
    }

    /**
     * Pagina a listagem até completar o limite configurado ou acabar o `has_more`.
     *
     * @return list<TiktokVideoData>
     */
    private function fetchVideos(string $accessToken): array
    {
        $limit = max(1, config()->integer('laravel-tiktok.max_videos', 20));
        $videos = [];
        $cursor = null;

        do {
            $page = $this->client->listVideos($accessToken, $limit - count($videos), $cursor);
            $videos = [...$videos, ...$page['videos']];
            $cursor = $page['cursor'];
        } while ($page['has_more'] && $page['videos'] !== [] && $cursor !== null && count($videos) < $limit);

        return array_slice($videos, 0, $limit);
    }

    /**
     * @param  list<TiktokVideoData>  $videos
     */
    private function mirror(array $videos): void
    {
        $tiktokIds = [];

        foreach ($videos as $data) {
            $video = TiktokVideo::query()->firstOrNew([
                'tiktok_id' => $data['id'],
            ]);

            if (! $video->exists) {
                $video->is_active = true;
            }

            $video->fill([
                'title' => $data['title'] !== null ? str($data['title'])->substr(0, 255)->toString() : null,
                'description' => $data['description'],
                'duration' => $data['duration'],
                'width' => $data['width'],
                'height' => $data['height'],
                'share_url' => $data['share_url'],
                'embed_link' => $data['embed_link'],
                'view_count' => $data['view_count'],
                'like_count' => $data['like_count'],
                'comment_count' => $data['comment_count'],
                'share_count' => $data['share_count'],
                'published_at' => $data['create_time'] !== null ? now()->setTimestamp($data['create_time']) : null,
            ])->save();

            $this->storeCover($video, $data['cover_image_url']);

            $tiktokIds[] = $data['id'];
        }

        TiktokVideo::query()
            ->whereNotIn('tiktok_id', $tiktokIds)
            ->get()
            ->each(fn (TiktokVideo $video) => $this->deleteVideo($video));
    }

    /**
     * Baixa a capa quando o vídeo ainda não tem uma no disco. Uma falha deixa o vídeo sem capa até o próximo sync.
     */
    private function storeCover(TiktokVideo $video, ?string $url): void
    {
        if ($video->cover !== null && Storage::exists($video->cover)) {
            return;
        }

        $cover = $url !== null ? $this->client->downloadCover($url) : null;
        $path = null;

        if ($cover !== null) {
            $path = $this->coverDirectory() . '/' . $video->tiktok_id . '.' . $cover['extension'];

            if (! Storage::put($path, $cover['contents'])) {
                $path = null;
            }
        }

        if ($path === null) {
            logger()->warning('TikTok cover download failed.', [
                'tiktok_id' => $video->tiktok_id,
            ]);
        }

        $video->update([
            'cover' => $path,
        ]);
    }

    private function deleteVideo(TiktokVideo $video): void
    {
        if ($video->cover !== null) {
            Storage::delete($video->cover);
        }

        $video->delete();
    }

    private function purge(): void
    {
        TiktokVideo::query()
            ->get()
            ->each(fn (TiktokVideo $video) => $this->deleteVideo($video));

        TiktokAccount::query()->delete();
    }

    private function recordFailure(TiktokAccount $account, TiktokApiException $exception): void
    {
        $account->update([
            'needs_reconnection' => $account->needs_reconnection || $exception->isTokenError(),
            'last_sync_error' => $exception->getMessage(),
        ]);

        logger()->error('TikTok sync failed.', [
            'code' => $exception->errorCode,
            'message' => $exception->getMessage(),
            'log_id' => $exception->logId,
        ]);
    }

    /**
     * @param  TiktokToken  $token
     * @return array{access_token: string, access_token_expires_at: CarbonInterface, refresh_token: string, refresh_token_expires_at: CarbonInterface, scopes: list<string>}
     */
    private function tokenAttributes(array $token): array
    {
        return [
            'access_token' => $token['access_token'],
            'access_token_expires_at' => now()->addSeconds($token['expires_in']),
            'refresh_token' => $token['refresh_token'],
            'refresh_token_expires_at' => now()->addSeconds($token['refresh_expires_in']),
            'scopes' => $this->parseScopes($token['scope']),
        ];
    }

    /**
     * @return list<string>
     */
    private function parseScopes(string $scope): array
    {
        return array_values(str($scope)
            ->explode(',')
            ->map(static fn (string $item): string => mb_trim($item))
            ->filter(static fn (string $item): bool => $item !== '')
            ->all());
    }

    private function coverDirectory(): string
    {
        return config()->string('laravel-tiktok.cover_directory', 'tiktok');
    }
}
