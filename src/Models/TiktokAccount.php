<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Models;

use Agenciafmd\Tiktok\Database\Factories\TiktokAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

#[UseFactory(TiktokAccountFactory::class)]
#[Hidden([
    'access_token',
    'refresh_token',
])]
final class TiktokAccount extends Model
{
    /** @use HasFactory<TiktokAccountFactory> */
    use HasFactory;

    public function hasExpiredRefreshToken(): bool
    {
        return $this->refresh_token_expires_at->isPast();
    }

    public function accessTokenExpiresSoon(): bool
    {
        return $this->access_token_expires_at->lessThanOrEqualTo(now()->addMinutes(5));
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'scopes' => 'array',
            'needs_reconnection' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }
}
