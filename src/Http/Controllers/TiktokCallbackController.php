<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Http\Controllers;

use Agenciafmd\Tiktok\Exceptions\TiktokApiException;
use Agenciafmd\Tiktok\Models\TiktokVideo;
use Agenciafmd\Tiktok\Resources\TiktokVideos\TiktokVideoResource;
use Agenciafmd\Tiktok\Services\TiktokService;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Recebe o retorno da autorização do TikTok (redirect URI do app).
 */
final class TiktokCallbackController
{
    public function __invoke(Request $request): RedirectResponse
    {
        Gate::authorize('connect', TiktokVideo::class);

        $expectedState = session()->pull(TiktokService::STATE_SESSION_KEY);
        $state = $request->query('state');

        abort_unless(
            is_string($expectedState) && is_string($state) && hash_equals($expectedState, $state),
            403,
            __('Invalid TikTok authorization state.'),
        );

        $redirect = redirect(TiktokVideoResource::getUrl('index'));
        $code = $request->query('code');

        if ($request->filled('error') || ! is_string($code) || $code === '') {
            Notification::make()
                ->title(__('The TikTok account was not connected.'))
                ->warning()
                ->send();

            return $redirect;
        }

        $service = TiktokService::make();

        try {
            $account = $service->connect($code);
        } catch (TiktokApiException $tiktokApiException) {
            logger()->error('TikTok connection failed.', [
                'code' => $tiktokApiException->errorCode,
                'message' => $tiktokApiException->getMessage(),
                'log_id' => $tiktokApiException->logId,
            ]);

            Notification::make()
                ->title(__('The TikTok account was not connected.'))
                ->body($tiktokApiException->getMessage())
                ->danger()
                ->send();

            return $redirect;
        }

        try {
            $service->sync();
        } catch (TiktokApiException $tiktokApiException) {
            Notification::make()
                ->title(__('TikTok account :name connected, but the sync failed.', ['name' => $account->display_name]))
                ->body($tiktokApiException->getMessage())
                ->warning()
                ->send();

            return $redirect;
        }

        Notification::make()
            ->title(__('TikTok account :name connected.', ['name' => $account->display_name]))
            ->success()
            ->send();

        return $redirect;
    }
}
