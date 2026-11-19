<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Commands;

use Agenciafmd\Tiktok\Exceptions\TiktokApiException;
use Agenciafmd\Tiktok\Models\TiktokAccount;
use Agenciafmd\Tiktok\Services\TiktokService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Sync the latest public videos of the connected TikTok account')]
#[Signature('tiktok:sync')]
final class SyncTiktokVideos extends Command
{
    public function handle(): int
    {
        $service = TiktokService::make();

        if (! $service->account() instanceof TiktokAccount) {
            $this->components->info('No TikTok account connected.');

            return self::SUCCESS;
        }

        try {
            $service->sync();
        } catch (TiktokApiException $tiktokApiException) {
            $this->components->error("TikTok sync failed: {$tiktokApiException->getMessage()}");

            return self::FAILURE;
        }

        $this->components->info('TikTok videos synced.');

        return self::SUCCESS;
    }
}
