<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tiktok_accounts', static function (Blueprint $table): void {
            $table->id();
            $table->string('open_id')
                ->unique();
            $table->string('display_name');
            $table->string('username')
                ->nullable();
            $table->text('avatar_url')
                ->nullable();
            $table->text('access_token');
            $table->timestamp('access_token_expires_at');
            $table->text('refresh_token');
            $table->timestamp('refresh_token_expires_at');
            $table->text('scopes')
                ->nullable();
            $table->boolean('needs_reconnection')
                ->default(false)
                ->unsigned();
            $table->timestamp('last_synced_at')
                ->nullable();
            $table->text('last_sync_error')
                ->nullable();
            $table->timestamps();
        });
    }
};
