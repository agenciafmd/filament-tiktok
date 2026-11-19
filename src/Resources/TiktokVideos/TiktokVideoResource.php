<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Resources\TiktokVideos;

use Agenciafmd\Tiktok\Models\TiktokVideo;
use Agenciafmd\Tiktok\Resources\TiktokVideos\Pages\ListTiktokVideos;
use Agenciafmd\Tiktok\Resources\TiktokVideos\Tables\TiktokVideosTable;
use BackedEnum;
use Daljo25\FilamentTablerIcons\Enums\TablerIcon;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Override;

final class TiktokVideoResource extends Resource
{
    protected static ?string $slug = 'tiktok-videos';

    protected static ?string $model = TiktokVideo::class;

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::BrandTiktok;

    protected static ?string $recordTitleAttribute = 'title';

    #[Override]
    public static function getModelLabel(): string
    {
        return __('TikTok video');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('TikTok videos');
    }

    /**
     * @return array{connect: string, sync: string, configure: string}
     */
    public static function getExtraPermissions(): array
    {
        return [
            'connect' => __('connect'),
            'sync' => __('sync'),
            'configure' => __('configure'),
        ];
    }

    #[Override]
    public static function getNavigationSort(): int
    {
        return config()->integer('laravel-tiktok.navigation_sort');
    }

    #[Override]
    public static function getNavigationGroup(): ?string
    {
        $navigationGroup = config('laravel-tiktok.navigation_group');

        return is_string($navigationGroup) ? $navigationGroup : null;
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return TiktokVideosTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListTiktokVideos::route('/'),
        ];
    }
}
