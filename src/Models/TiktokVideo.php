<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Models;

use Agenciafmd\Admix\Traits\WithScopes;
use Agenciafmd\Tiktok\Database\Factories\TiktokVideoFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Override;

#[UseFactory(TiktokVideoFactory::class)]
final class TiktokVideo extends Model
{
    /** @use HasFactory<TiktokVideoFactory> */
    use HasFactory;

    use WithScopes;

    /**
     * @var array<string, 'asc'|'desc'>
     */
    protected array $defaultSort = [
        'is_active' => 'desc',
        'published_at' => 'desc',
    ];

    /**
     * URL pública da capa armazenada no disco padrão.
     *
     * @return Attribute<string|null, never>
     */
    protected function coverUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->cover !== null
            ? Storage::url($this->cover)
            : null);
    }

    /**
     * Título do vídeo, ou o início da descrição quando o vídeo não tem título.
     *
     * @return Attribute<string, never>
     */
    protected function displayTitle(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->title !== null && $this->title !== '') {
                return $this->title;
            }

            return str($this->description ?? '')
                ->squish()
                ->limit(80)
                ->toString();
        });
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'duration' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'view_count' => 'integer',
            'like_count' => 'integer',
            'comment_count' => 'integer',
            'share_count' => 'integer',
            'published_at' => 'datetime',
        ];
    }
}
