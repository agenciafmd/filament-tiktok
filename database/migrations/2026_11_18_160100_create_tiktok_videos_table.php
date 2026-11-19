<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tiktok_videos', static function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_active')
                ->default(true)
                ->unsigned()
                ->index();
            $table->string('tiktok_id')
                ->unique();
            $table->string('title')
                ->nullable();
            $table->text('description')
                ->nullable();
            $table->unsignedInteger('duration')
                ->nullable();
            $table->unsignedInteger('width')
                ->nullable();
            $table->unsignedInteger('height')
                ->nullable();
            $table->string('cover')
                ->nullable();
            $table->text('share_url')
                ->nullable();
            $table->text('embed_link')
                ->nullable();
            $table->unsignedBigInteger('view_count')
                ->nullable();
            $table->unsignedBigInteger('like_count')
                ->nullable();
            $table->unsignedBigInteger('comment_count')
                ->nullable();
            $table->unsignedBigInteger('share_count')
                ->nullable();
            $table->timestamp('published_at')
                ->nullable();
            $table->timestamps();
        });
    }
};
