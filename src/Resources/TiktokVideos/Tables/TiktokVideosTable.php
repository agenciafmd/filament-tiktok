<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Resources\TiktokVideos\Tables;

use Agenciafmd\Tiktok\Models\TiktokVideo;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class TiktokVideosTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('cover')
                    ->translateLabel()
                    ->disk(config()->string('filesystems.default'))
                    ->visibility('public')
                    ->imageHeight(96),
                TextColumn::make('display_title')
                    ->label(__('Title'))
                    ->url(fn (TiktokVideo $record): ?string => $record->share_url)
                    ->openUrlInNewTab()
                    ->wrap()
                    ->searchable([
                        'title',
                        'description',
                    ]),
                TextColumn::make('published_at')
                    ->translateLabel()
                    ->dateTime(config()->string('filament-admix.timestamp.format', 'd/m/Y H:i:s'))
                    ->sortable(),
                TextColumn::make('view_count')
                    ->translateLabel()
                    ->numeric()
                    ->sortable(),
                TextColumn::make('like_count')
                    ->translateLabel()
                    ->numeric()
                    ->sortable(),
                ToggleColumn::make('is_active')
                    ->translateLabel()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->translateLabel(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->sort());
    }
}
