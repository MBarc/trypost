<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Support\Workspace\MemberPermissions;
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
        return self::readsMembers()
            ? ['identify', 'email', 'guilds', 'guilds.members.read']
            : ['identify', 'email', 'guilds'];
    }

    /**
     * Member objects (with roles) are read when roles gate sign-in or when
     * Discord roles decide permissions.
     */
    private static function readsMembers(): bool
    {
        return filled(config('trypost.discord_auth_allowed_role_ids'))
            || MemberPermissions::enabled();
    }

    /**
     * Whether the Discord user behind this OAuth token may sign in: a member
     * of one of the allowed servers and, when roles are configured, holding
     * one of those roles in one of them. Any API failure refuses (fails
     * closed), and so does an empty server list.
     */
    public static function execute(string $accessToken): bool
    {
        return self::check($accessToken)['allowed'];
    }

    /**
     * Whether the user may sign in, plus their role ids across the allowed
     * servers when member objects were read. `role_ids` is null when they were
     * not read or any server gave an unclear answer (an error other than "not
     * a member"), so the caller keeps the last known roles.
     *
     * @return array{allowed: bool, role_ids: list<string>|null}
     */
    public static function check(string $accessToken): array
    {
        $allowedGuildIds = (array) config('trypost.discord_auth_allowed_guild_ids');
        $allowedRoleIds = (array) config('trypost.discord_auth_allowed_role_ids');

        if ($allowedGuildIds === []) {
            return ['allowed' => false, 'role_ids' => null];
        }

        try {
            if (! self::readsMembers()) {
                return ['allowed' => self::isInAllowedGuild($accessToken, $allowedGuildIds), 'role_ids' => null];
            }

            return self::readMembers($accessToken, $allowedGuildIds, $allowedRoleIds);
        } catch (ConnectionException) {
            return ['allowed' => false, 'role_ids' => null];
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
     * proves membership and returns the user's roles there. With roles
     * listed, one of them is needed in one of the servers.
     *
     * @param  list<string>  $allowedGuildIds
     * @param  list<string>  $allowedRoleIds
     * @return array{allowed: bool, role_ids: list<string>|null}
     */
    private static function readMembers(string $accessToken, array $allowedGuildIds, array $allowedRoleIds): array
    {
        $isMember = false;
        $certain = true;
        $roleIds = [];

        foreach ($allowedGuildIds as $guildId) {
            $response = self::client($accessToken)->get("/users/@me/guilds/{$guildId}/member");

            if (! $response->successful()) {
                $certain = $certain && in_array($response->status(), [403, 404], true);

                continue;
            }

            $isMember = true;

            foreach ((array) $response->json('roles') as $roleId) {
                $roleIds[] = (string) $roleId;
            }
        }

        $allowed = $isMember && ($allowedRoleIds === [] || array_intersect($roleIds, $allowedRoleIds) !== []);

        return ['allowed' => $allowed, 'role_ids' => $certain ? array_values(array_unique($roleIds)) : null];
    }

    private static function client(string $accessToken): PendingRequest
    {
        return Http::baseUrl((string) config('trypost.platforms.discord.api'))
            ->withToken($accessToken)
            ->acceptJson()
            ->timeout(10);
    }
}
