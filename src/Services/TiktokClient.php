<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Services;

use Agenciafmd\Tiktok\Exceptions\TiktokApiException;
use Agenciafmd\Tiktok\Models\TiktokCredential;
use finfo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Chamadas HTTP à API v2 do TikTok (Login Kit + Display API).
 *
 * @phpstan-type TiktokToken array{open_id: string, scope: string, access_token: string, expires_in: int, refresh_token: string, refresh_expires_in: int}
 * @phpstan-type TiktokUser array{open_id: string, display_name: string, username: string|null, avatar_url: string|null}
 * @phpstan-type TiktokVideoData array{id: string, title: string|null, description: string|null, duration: int|null, width: int|null, height: int|null, cover_image_url: string|null, share_url: string|null, embed_link: string|null, view_count: int|null, like_count: int|null, comment_count: int|null, share_count: int|null, create_time: int|null}
 * @phpstan-type TiktokVideoPage array{videos: list<TiktokVideoData>, cursor: int|null, has_more: bool}
 * @phpstan-type TiktokCover array{contents: string, extension: string}
 */
final class TiktokClient
{
    public const int MAX_VIDEOS_PER_PAGE = 20;

    private const string API_URL = 'https://open.tiktokapis.com';

    private const string AUTHORIZE_URL = 'https://www.tiktok.com/v2/auth/authorize/';

    private const string VIDEO_FIELDS = 'id,title,video_description,duration,width,height,cover_image_url,share_url,embed_link,create_time,view_count,like_count,comment_count,share_count';

    /**
     * @var array<string, string>
     */
    private const array COVER_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];

    public static function make(): static
    {
        return resolve(self::class);
    }

    /**
     * Credenciais do app do cliente, cadastradas pelo painel.
     */
    public function credential(): ?TiktokCredential
    {
        return TiktokCredential::query()
            ->latest('id')
            ->first();
    }

    public function hasCredentials(): bool
    {
        return $this->credential() instanceof TiktokCredential;
    }

    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        return array_values(collect(config()->array('laravel-tiktok.scopes', []))
            ->filter(static fn (mixed $scope): bool => is_string($scope) && $scope !== '')
            ->all());
    }

    public function redirectUri(): string
    {
        return route('filament.admix.tiktok.callback');
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTHORIZE_URL . '?' . Arr::query([
            'client_key' => $this->requiredCredential()->client_key,
            'scope' => implode(',', $this->scopes()),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(),
            'state' => $state,
        ]);
    }

    /**
     * @return TiktokToken
     */
    public function exchangeCode(string $code): array
    {
        $credential = $this->requiredCredential();

        return $this->token([
            'client_key' => $credential->client_key,
            'client_secret' => $credential->client_secret,
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri(),
        ]);
    }

    /**
     * @return TiktokToken
     */
    public function refreshToken(string $refreshToken): array
    {
        $credential = $this->requiredCredential();

        return $this->token([
            'client_key' => $credential->client_key,
            'client_secret' => $credential->client_secret,
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    public function revoke(string $accessToken): void
    {
        $credential = $this->requiredCredential();

        $this->oauthRequest('/v2/oauth/revoke/', [
            'client_key' => $credential->client_key,
            'client_secret' => $credential->client_secret,
            'token' => $accessToken,
        ]);
    }

    /**
     * O `username` só é pedido com o escopo `user.info.profile`.
     *
     * @return TiktokUser
     */
    public function userInfo(string $accessToken, bool $withUsername): array
    {
        $fields = ['open_id', 'display_name', 'avatar_url'];

        if ($withUsername) {
            $fields[] = 'username';
        }

        $data = $this->apiRequest('get', '/v2/user/info/', $accessToken, [
            'fields' => implode(',', $fields),
        ]);

        $user = $data['user'] ?? null;

        if (! is_array($user)) {
            throw $this->invalidResponse();
        }

        return [
            'open_id' => $this->requiredString($user, 'open_id'),
            'display_name' => $this->optionalString($user, 'display_name') ?? '',
            'username' => $this->optionalString($user, 'username'),
            'avatar_url' => $this->optionalString($user, 'avatar_url'),
        ];
    }

    /**
     * Vídeos públicos da conta, do mais novo para o mais antigo.
     *
     * @return TiktokVideoPage
     */
    public function listVideos(string $accessToken, int $maxCount, ?int $cursor = null): array
    {
        $body = [
            'max_count' => max(1, min($maxCount, self::MAX_VIDEOS_PER_PAGE)),
        ];

        if ($cursor !== null) {
            $body['cursor'] = $cursor;
        }

        $data = $this->apiRequest('post', '/v2/video/list/', $accessToken, [
            'fields' => self::VIDEO_FIELDS,
        ], $body);

        $videos = [];

        foreach (is_array($data['videos'] ?? null) ? $data['videos'] : [] as $video) {
            $normalizedVideo = is_array($video) ? $this->normalizeVideo($video) : null;

            if ($normalizedVideo !== null) {
                $videos[] = $normalizedVideo;
            }
        }

        $nextCursor = $data['cursor'] ?? null;

        return [
            'videos' => $videos,
            'cursor' => is_int($nextCursor) ? $nextCursor : null,
            'has_more' => ($data['has_more'] ?? false) === true,
        ];
    }

    /**
     * Baixa a capa e identifica o formato pelo conteúdo. Devolve `null` em qualquer falha.
     *
     * @return TiktokCover|null
     */
    public function downloadCover(string $url): ?array
    {
        try {
            $response = Http::timeout(15)
                ->connectTimeout(5)
                ->get($url);
        } catch (ConnectionException) {
            return null;
        }

        $contents = $response->body();

        if ($response->failed() || $contents === '') {
            return null;
        }

        $extension = self::COVER_EXTENSIONS[new finfo(FILEINFO_MIME_TYPE)->buffer($contents)] ?? null;

        if ($extension === null) {
            return null;
        }

        return [
            'contents' => $contents,
            'extension' => $extension,
        ];
    }

    /**
     * @param  array<string, string>  $form
     * @return TiktokToken
     */
    private function token(array $form): array
    {
        $json = $this->oauthRequest('/v2/oauth/token/', $form);

        return [
            'open_id' => $this->requiredString($json, 'open_id'),
            'scope' => $this->optionalString($json, 'scope') ?? '',
            'access_token' => $this->requiredString($json, 'access_token'),
            'expires_in' => $this->requiredInt($json, 'expires_in'),
            'refresh_token' => $this->requiredString($json, 'refresh_token'),
            'refresh_expires_in' => $this->requiredInt($json, 'refresh_expires_in'),
        ];
    }

    /**
     * Endpoints OAuth: corpo form-urlencoded e erro no formato `{error, error_description, log_id}`.
     *
     * @param  array<string, string>  $form
     * @return array<array-key, mixed>
     */
    private function oauthRequest(string $path, array $form): array
    {
        try {
            $response = $this->http()
                ->asForm()
                ->withHeaders([
                    'Cache-Control' => 'no-cache',
                ])
                ->post($path, $form);
        } catch (ConnectionException $connectionException) {
            throw $this->connectionError($connectionException);
        }

        return $this->decode($response);
    }

    /**
     * Endpoints da API v2: token Bearer e erro no formato `{error: {code, message, log_id}}`.
     *
     * @param  array<string, string>  $query
     * @param  array<string, int>  $body
     * @return array<array-key, mixed> o conteúdo de `data`
     */
    private function apiRequest(string $method, string $path, string $accessToken, array $query, array $body = []): array
    {
        try {
            $request = $this->http()
                ->withToken($accessToken)
                ->withQueryParameters($query);

            $response = $method === 'get'
                ? $request->get($path)
                : $request->asJson()->post($path, $body);
        } catch (ConnectionException $connectionException) {
            throw $this->connectionError($connectionException);
        }

        $data = $this->decode($response)['data'] ?? null;

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(Response $response): array
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];

        $error = $json['error'] ?? null;

        if (is_string($error) && $error !== '') {
            throw new TiktokApiException(
                $error,
                $this->optionalString($json, 'error_description') ?? '',
                $this->optionalString($json, 'log_id'),
            );
        }

        if (is_array($error) && is_string($error['code'] ?? null) && $error['code'] !== 'ok') {
            throw new TiktokApiException(
                $error['code'],
                $this->optionalString($error, 'message') ?? '',
                $this->optionalString($error, 'log_id'),
            );
        }

        if ($response->failed()) {
            throw new TiktokApiException('http_' . $response->status(), __('TikTok answered with HTTP status :status.', [
                'status' => $response->status(),
            ]));
        }

        return $json;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::API_URL)
            ->acceptJson()
            ->timeout(15)
            ->connectTimeout(5)
            ->retry(2, 250, static fn (Throwable $exception): bool => $exception instanceof ConnectionException, throw: false);
    }

    /**
     * @param  array<array-key, mixed>  $video
     * @return TiktokVideoData|null
     */
    private function normalizeVideo(array $video): ?array
    {
        $id = $video['id'] ?? null;
        $id = is_int($id) ? (string) $id : $id;

        if (! is_string($id) || $id === '') {
            return null;
        }

        return [
            'id' => $id,
            'title' => $this->optionalString($video, 'title'),
            'description' => $this->optionalString($video, 'video_description'),
            'duration' => $this->optionalInt($video, 'duration'),
            'width' => $this->optionalInt($video, 'width'),
            'height' => $this->optionalInt($video, 'height'),
            'cover_image_url' => $this->optionalString($video, 'cover_image_url'),
            'share_url' => $this->optionalString($video, 'share_url'),
            'embed_link' => $this->optionalString($video, 'embed_link'),
            'view_count' => $this->optionalInt($video, 'view_count'),
            'like_count' => $this->optionalInt($video, 'like_count'),
            'comment_count' => $this->optionalInt($video, 'comment_count'),
            'share_count' => $this->optionalInt($video, 'share_count'),
            'create_time' => $this->optionalInt($video, 'create_time'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function requiredString(array $data, string $key): string
    {
        return $this->optionalString($data, $key) ?? throw $this->invalidResponse();
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function requiredInt(array $data, string $key): int
    {
        return $this->optionalInt($data, $key) ?? throw $this->invalidResponse();
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function optionalInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    private function invalidResponse(): TiktokApiException
    {
        return new TiktokApiException('invalid_response', __('TikTok answered with an unexpected response.'));
    }

    private function connectionError(ConnectionException $exception): TiktokApiException
    {
        return new TiktokApiException('connection_error', __('Could not reach TikTok.'), previous: $exception);
    }

    private function requiredCredential(): TiktokCredential
    {
        return $this->credential() ?? throw new TiktokApiException('missing_credentials', __('Fill in the TikTok app credentials.'));
    }
}
