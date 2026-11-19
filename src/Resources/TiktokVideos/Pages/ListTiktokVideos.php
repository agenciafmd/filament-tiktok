<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Resources\TiktokVideos\Pages;

use Agenciafmd\Tiktok\Exceptions\TiktokApiException;
use Agenciafmd\Tiktok\Models\TiktokAccount;
use Agenciafmd\Tiktok\Resources\TiktokVideos\TiktokVideoResource;
use Agenciafmd\Tiktok\Services\TiktokClient;
use Agenciafmd\Tiktok\Services\TiktokService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\HtmlString;
use Override;

final class ListTiktokVideos extends ListRecords
{
    protected static string $resource = TiktokVideoResource::class;

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->connectionStatus(),
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            ]);
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('credentials')
                ->label(__('App credentials'))
                ->icon(Heroicon::OutlinedKey)
                ->color('gray')
                ->authorize('configure')
                ->modalHeading(__('TikTok app credentials'))
                ->modalDescription(__('Client key and client secret of the client app in TikTok for Developers.'))
                ->modalSubmitActionLabel(__('Save'))
                ->fillForm(fn (): array => [
                    'client_key' => TiktokService::make()->credential()?->client_key,
                ])
                ->schema([
                    TextEntry::make('redirect_uri')
                        ->label(__('Redirect URI'))
                        ->state(fn (): string => TiktokClient::make()->redirectUri())
                        ->helperText(__('Register this URL in the Login Kit of the app.'))
                        ->copyable(),
                    TextInput::make('client_key')
                        ->label(__('Client key'))
                        ->required()
                        ->maxLength(255),
                    TextInput::make('client_secret')
                        ->label(__('Client secret'))
                        ->password()
                        ->revealable()
                        ->required(fn (): bool => ! TiktokService::make()->hasCredentials())
                        ->helperText(function (): ?string {
                            if (! TiktokService::make()->hasCredentials()) {
                                return null;
                            }

                            $message = __('Leave it blank to keep the current secret.');

                            return is_string($message) ? $message : null;
                        })
                        ->maxLength(255),
                ])
                ->action(function (array $data): void {
                    $clientKey = $data['client_key'] ?? null;
                    $clientSecret = $data['client_secret'] ?? null;

                    TiktokService::make()->saveCredentials(
                        is_string($clientKey) ? $clientKey : '',
                        is_string($clientSecret) ? $clientSecret : null,
                    );

                    Notification::make()
                        ->title(__('TikTok app credentials saved.'))
                        ->success()
                        ->send();
                }),
            Action::make('connect')
                ->label(fn (): string => TiktokService::make()->account() instanceof TiktokAccount
                    ? __('Reconnect TikTok')
                    : __('Connect TikTok'))
                ->icon(Heroicon::OutlinedLink)
                ->color(fn (): string => $this->needsAttention() ? 'warning' : 'primary')
                ->authorize('connect')
                ->disabled(fn (): bool => ! TiktokService::make()->hasCredentials())
                ->tooltip(function (): ?string {
                    if (TiktokService::make()->hasCredentials()) {
                        return null;
                    }

                    $message = __('Fill in the TikTok app credentials to connect the account.');

                    return is_string($message) ? $message : null;
                })
                ->action(function (): void {
                    $this->redirect(TiktokService::make()->authorizationUrl());
                }),
            Action::make('sync')
                ->label(__('Sync now'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->authorize('sync')
                ->visible(fn (): bool => TiktokService::make()->account() instanceof TiktokAccount)
                ->action(function (): void {
                    try {
                        TiktokService::make()->sync();
                    } catch (TiktokApiException $tiktokApiException) {
                        Notification::make()
                            ->title(__('TikTok sync failed.'))
                            ->body($tiktokApiException->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('TikTok videos synced.'))
                        ->success()
                        ->send();
                }),
            Action::make('disconnect')
                ->label(__('Disconnect'))
                ->icon(Heroicon::OutlinedLinkSlash)
                ->color('danger')
                ->authorize('connect')
                ->requiresConfirmation()
                ->modalDescription(__('The TikTok access will be revoked and the synced videos will be removed from the site.'))
                ->visible(fn (): bool => TiktokService::make()->account() instanceof TiktokAccount)
                ->action(function (): void {
                    TiktokService::make()->disconnect();

                    Notification::make()
                        ->title(__('TikTok account disconnected.'))
                        ->success()
                        ->send();
                }),
        ];
    }

    private function connectionStatus(): Callout
    {
        $status = TiktokService::make()->connectionStatus();
        $account = $status['account'];

        if ($account === null) {
            return Callout::make(__('No TikTok account connected'))
                ->description(__('Connect the client TikTok account to sync the videos.'))
                ->info();
        }

        $timestampFormat = config()->string('filament-admix.timestamp.format', 'd/m/Y H:i:s');
        $details = collect([
            __('Last sync: :date', [
                'date' => $account->last_synced_at?->format($timestampFormat) ?? __('never'),
            ]),
            __('Connection valid until: :date', [
                'date' => $account->refresh_token_expires_at->format($timestampFormat),
            ]),
        ]);

        if ($account->last_sync_error !== null) {
            $details->push(__('Last error: :error', [
                'error' => $account->last_sync_error,
            ]));
        }

        $description = new HtmlString($details
            ->map(fn (string $detail): string => e($detail))
            ->implode('<br>'));

        $name = $account->username !== null
            ? "{$account->display_name} (@{$account->username})"
            : $account->display_name;

        if ($status['needs_reconnection']) {
            return Callout::make(__('The connection with :name needs to be renewed. Reconnect the account.', ['name' => $name]))
                ->description($description)
                ->danger();
        }

        if ($status['expires_soon']) {
            return Callout::make(__('The connection with :name expires soon. Reconnect the account.', ['name' => $name]))
                ->description($description)
                ->warning();
        }

        $callout = Callout::make(__('Connected as :name', ['name' => $name]))
            ->description($description);

        return $account->last_sync_error !== null
            ? $callout->warning()
            : $callout->success();
    }

    private function needsAttention(): bool
    {
        $status = TiktokService::make()->connectionStatus();

        return $status['needs_reconnection'] || $status['expires_soon'];
    }
}
