<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fork-only defaults for the TerraNova Studios server: Owner gets every
 * permission, Marketing Team connects accounts, publishes directly and manages
 * repurposes. Applied to the Discord join workspace only, and only when that
 * workspace has no mapping yet, so it never overwrites edits made in Settings.
 * Elsewhere (no join workspace configured) it does nothing.
 */
return new class extends Migration
{
    private const string GUILD_ID = '1531866278229442620';

    /** @var array<string, array{name: string, color: int, position: int, permissions: list<string>}> */
    private const array ROLES = [
        '1532023002588254409' => [
            'name' => 'Owner',
            'color' => 15277667,
            'position' => 17,
            'permissions' => ['manage_accounts', 'manage_team', 'manage_webhooks', 'manage_repurposes', 'manage_settings', 'publish_directly'],
        ],
        '1586472596419907685' => [
            'name' => 'Marketing Team',
            'color' => 15277667,
            'position' => 7,
            'permissions' => ['manage_accounts', 'manage_repurposes', 'publish_directly'],
        ],
    ];

    public function up(): void
    {
        $workspaceId = config('trypost.discord_auth_join_workspace_id');

        if (blank($workspaceId) || ! DB::table('workspaces')->where('id', $workspaceId)->exists()) {
            return;
        }

        if (DB::table('workspace_discord_role_permissions')->where('workspace_id', $workspaceId)->exists()) {
            return;
        }

        $now = now();

        foreach (self::ROLES as $roleId => $role) {
            DB::table('discord_roles')->insertOrIgnore([
                'id' => $roleId,
                'guild_id' => self::GUILD_ID,
                'name' => $role['name'],
                'color' => $role['color'],
                'position' => $role['position'],
                'synced_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('workspace_discord_role_permissions')->insert([
                'id' => (string) Str::uuid7(),
                'workspace_id' => $workspaceId,
                'discord_role_id' => $roleId,
                'permissions' => json_encode($role['permissions']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Data only; the table migration's down removes it.
    }
};
