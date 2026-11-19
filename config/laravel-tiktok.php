<?php

declare(strict_types=1);

return [
    'name' => 'TikTok',
    'navigation_group' => null,
    'navigation_sort' => 7,
    'scopes' => [
        'user.info.basic',
        'user.info.profile',
        'video.list',
    ],
    'max_videos' => (int) env('TIKTOK_MAX_VIDEOS', 20),
    'cover_directory' => 'tiktok',
    'expiration_warning_days' => 14,
];
