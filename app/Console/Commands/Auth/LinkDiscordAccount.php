<?php

declare(strict_types=1);

namespace App\Console\Commands\Auth;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Recovery path for Discord-only installs: links a Discord user ID to an
 * existing account, so that account signs in with Discord even when its
 * Discord email differs from the account email.
 */
#[Signature('auth:link-discord {email : Email of the TryPost account} {discord_id : Discord user ID (Developer Mode, Copy User ID)} {--move : Take the Discord ID from another account that holds it}')]
#[Description('Link a Discord user ID to a TryPost account for Discord sign-in')]
class LinkDiscordAccount extends Command
{
    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $discordId = (string) $this->argument('discord_id');

        if (! ctype_digit($discordId)) {
            $this->error('A Discord user ID is a number, e.g. 123456789012345678.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user) {
            $this->error("No account uses {$email}.");

            return self::FAILURE;
        }

        $holder = User::query()
            ->where('discord_id', $discordId)
            ->whereKeyNot($user->id)
            ->first();

        if ($holder && ! $this->option('move')) {
            $this->error("Discord ID {$discordId} is already linked to {$holder->email}. Re-run with --move to move it.");

            return self::FAILURE;
        }

        $holder?->update(['discord_id' => null]);
        $user->update(['discord_id' => $discordId]);

        $this->info("Linked Discord ID {$discordId} to {$email}.".($holder ? " Removed it from {$holder->email}." : ''));

        return self::SUCCESS;
    }
}
