<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Models;

use Agenciafmd\Tiktok\Database\Factories\TiktokCredentialFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Credenciais do app do cliente no TikTok for Developers. O site tem no máximo um registro.
 */
#[UseFactory(TiktokCredentialFactory::class)]
#[Hidden([
    'client_secret',
])]
final class TiktokCredential extends Model
{
    /** @use HasFactory<TiktokCredentialFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
        ];
    }
}
