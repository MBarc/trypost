<?php

declare(strict_types=1);

namespace App\Enums\Auth;

use Illuminate\Support\Facades\Log;

enum SocialAuthProvider: string
{
    case Google = 'google';
    case GitHub = 'github';
    case Discord = 'discord';

    public function label(): string
    {
        return match ($this) {
            self::Google => 'Google',
            self::GitHub => 'GitHub',
            self::Discord => 'Discord',
        };
    }

    /**
     * Discord fails closed: enabled without an allowed server it stays off
     * (hidden button, 404 routes) and logs why, once per request.
     */
    public function isEnabled(): bool
    {
        $enabled = (bool) config("trypost.{$this->value}_auth_enabled");

        if ($enabled && $this === self::Discord && blank(config('trypost.discord_auth_allowed_guild_ids'))) {
            once(fn () => Log::warning('Discord sign-in is enabled but DISCORD_ALLOWED_GUILD_IDS is empty; Discord sign-in stays off until it lists at least one server ID.'));

            return false;
        }

        return $enabled;
    }
}
