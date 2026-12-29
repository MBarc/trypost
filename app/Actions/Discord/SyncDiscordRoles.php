<?php

declare(strict_types=1);

namespace App\Actions\Discord;

use App\Models\DiscordRole;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Mirrors the allowed Discord servers' roles and refreshes every linked
 * member's role ids, with the role-sync bot token. Fails closed: a server
 * whose roles cannot be read keeps its last known roles, and a member whose
 * roles cannot be read for certain (any error other than "not a member")
 * keeps their last known roles. Leaving every server (Discord answers
 * "Unknown Member") clears a member's roles.
 */
class SyncDiscordRoles
{
    private const int UNKNOWN_MEMBER = 10007;

    /**
     * @return array{configured: bool, guilds_synced: int, guilds_failed: int, roles: int, members_synced: int, members_failed: int}
     */
    public static function execute(): array
    {
        $result = ['configured' => false, 'guilds_synced' => 0, 'guilds_failed' => 0, 'roles' => 0, 'members_synced' => 0, 'members_failed' => 0];

        $guildIds = (array) config('trypost.discord_auth_allowed_guild_ids');

        if (! config('trypost.discord_role_permissions') || $guildIds === [] || blank(config('trypost.discord_role_sync_bot_token'))) {
            return $result;
        }

        $result['configured'] = true;

        foreach ($guildIds as $guildId) {
            $count = self::syncGuildRoles((string) $guildId);

            if ($count === null) {
                $result['guilds_failed']++;
            } else {
                $result['guilds_synced']++;
                $result['roles'] += $count;
            }
        }

        // The bot could not read a server: members' roles there are unknown too,
        // so nobody's roles change this run.
        if ($result['guilds_failed'] > 0) {
            return $result;
        }

        User::query()->whereNotNull('discord_id')->each(function (User $user) use ($guildIds, &$result): void {
            $roleIds = self::memberRoleIds((string) $user->discord_id, $guildIds);

            if ($roleIds === null) {
                $result['members_failed']++;

                return;
            }

            self::store($user, $roleIds);
            $result['members_synced']++;
        });

        return $result;
    }

    /**
     * Records a member's role ids, as read just now, as their last known roles.
     *
     * @param  list<string>  $roleIds
     */
    public static function store(User $user, array $roleIds): void
    {
        $roleIds = array_values(array_unique($roleIds));
        sort($roleIds);

        $user->forceFill([
            'discord_role_ids' => $roleIds,
            'discord_roles_synced_at' => now(),
        ])->saveQuietly();
    }

    /**
     * @return int|null Roles stored, or null when the server's roles could not be read.
     */
    private static function syncGuildRoles(string $guildId): ?int
    {
        $response = self::request(fn (PendingRequest $client): Response => $client->get("/guilds/{$guildId}/roles"));

        if ($response === null || ! $response->successful() || ! is_array($response->json())) {
            Log::warning('Discord role sync: could not read the server roles; keeping the last known ones.', [
                'guild_id' => $guildId,
                'status' => $response?->status(),
            ]);

            return null;
        }

        $now = now();
        $ids = [];

        foreach ((array) $response->json() as $role) {
            $id = (string) data_get($role, 'id');

            if ($id === '') {
                continue;
            }

            $ids[] = $id;

            DiscordRole::query()->updateOrCreate(['id' => $id], [
                'guild_id' => $guildId,
                'name' => (string) data_get($role, 'name', ''),
                'color' => (int) data_get($role, 'color', 0),
                'position' => (int) data_get($role, 'position', 0),
                'synced_at' => $now,
            ]);
        }

        if ($ids !== []) {
            DiscordRole::query()->where('guild_id', $guildId)->whereNotIn('id', $ids)->delete();
        }

        return count($ids);
    }

    /**
     * The member's role ids across the allowed servers, or null when any
     * server answered with something other than the member or "not a member".
     *
     * @param  list<string>  $guildIds
     * @return list<string>|null
     */
    private static function memberRoleIds(string $discordId, array $guildIds): ?array
    {
        $roleIds = [];

        foreach ($guildIds as $guildId) {
            $response = self::request(fn (PendingRequest $client): Response => $client->get("/guilds/{$guildId}/members/{$discordId}"));

            // Only Discord's "Unknown Member" (10007) proves they are not in the
            // server; any other 404 (say the bot was removed) is a failure.
            if ($response !== null && $response->status() === 404 && (int) $response->json('code') === self::UNKNOWN_MEMBER) {
                continue;
            }

            if ($response === null || ! $response->successful()) {
                Log::warning('Discord role sync: could not read a member; keeping their last known roles.', [
                    'guild_id' => $guildId,
                    'discord_id' => $discordId,
                    'status' => $response?->status(),
                ]);

                return null;
            }

            foreach ((array) $response->json('roles') as $roleId) {
                $roleIds[] = (string) $roleId;
            }
        }

        return $roleIds;
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     */
    private static function request(callable $send): ?Response
    {
        try {
            return $send(
                Http::baseUrl((string) config('trypost.platforms.discord.api'))
                    ->withHeaders(['Authorization' => 'Bot '.config('trypost.discord_role_sync_bot_token')])
                    ->acceptJson()
                    ->timeout(10)
            );
        } catch (ConnectionException) {
            return null;
        }
    }
}
