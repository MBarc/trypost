<?php

declare(strict_types=1);

namespace App\Console\Commands\Discord;

use App\Actions\Discord\SyncDiscordRoles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('discord:sync-roles')]
#[Description('Mirror the allowed Discord servers\' roles and refresh members\' Discord roles')]
class SyncDiscordRolesCommand extends Command
{
    public function handle(): int
    {
        $result = SyncDiscordRoles::execute();

        if (! $result['configured']) {
            $this->warn('Discord role sync is off: it needs DISCORD_ROLE_PERMISSIONS, DISCORD_ALLOWED_GUILD_IDS and DISCORD_ROLE_SYNC_BOT_TOKEN.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Servers synced %d (failed %d), roles %d, members synced %d (failed %d).',
            $result['guilds_synced'],
            $result['guilds_failed'],
            $result['roles'],
            $result['members_synced'],
            $result['members_failed'],
        ));

        return $result['guilds_failed'] === 0 && $result['members_failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
