<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class VerifyDiscordMembership
{
    /**
     * OAuth scopes for Discord sign-in: the profile and email, the server
     * list, and member details only when roles have to be checked.
     *
     * @return list<string>
     */
    public static function scopes(): array
    {
        return filled(config('trypost.discord_auth_allowed_role_ids'))
            ? ['identify', 'email', 'guilds', 'guilds.members.read']
            : ['identify', 'email', 'guilds'];
    }

    /**
     * Whether the Discord user behind this OAuth token may sign in: a member
     * of one of the allowed servers and, when roles are configured, holding
     * one of those roles in one of them. Any API failure refuses (fails
     * closed), and so does an empty server list.
     */
    public static function execute(string $accessToken): bool
    {
        $allowedGuildIds = (array) config('trypost.discord_auth_allowed_guild_ids');
        $allowedRoleIds = (array) config('trypost.discord_auth_allowed_role_ids');

        if ($allowedGuildIds === []) {
            return false;
        }

        try {
            return $allowedRoleIds === []
                ? self::isInAllowedGuild($accessToken, $allowedGuildIds)
                : self::holdsAllowedRole($accessToken, $allowedGuildIds, $allowedRoleIds);
        } catch (ConnectionException) {
            return false;
        }
    }

    /**
     * A user is in at most 200 servers, so one page of /users/@me/guilds
     * covers all of them.
     *
     * @param  list<string>  $allowedGuildIds
     */
    private static function isInAllowedGuild(string $accessToken, array $allowedGuildIds): bool
    {
        $response = self::client($accessToken)->get('/users/@me/guilds', ['limit' => 200]);

        if (! $response->successful()) {
            return false;
        }

        return collect((array) $response->json())
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->intersect($allowedGuildIds)
            ->isNotEmpty();
    }

    /**
     * The member endpoint answers only for servers the user is in, so it
     * proves membership and returns the user's roles there.
     *
     * @param  list<string>  $allowedGuildIds
     * @param  list<string>  $allowedRoleIds
     */
    private static function holdsAllowedRole(string $accessToken, array $allowedGuildIds, array $allowedRoleIds): bool
    {
        foreach ($allowedGuildIds as $guildId) {
            $response = self::client($accessToken)->get("/users/@me/guilds/{$guildId}/member");

            if (! $response->successful()) {
                continue;
            }

            $roles = collect((array) $response->json('roles'))->map(fn (mixed $id): string => (string) $id);

            if ($roles->intersect($allowedRoleIds)->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    private static function client(string $accessToken): PendingRequest
    {
        return Http::baseUrl((string) config('trypost.platforms.discord.api'))
            ->withToken($accessToken)
            ->acceptJson()
            ->timeout(10);
    }
}
