<?php

declare(strict_types=1);

use App\Models\DiscordRole;
use App\Models\WorkspaceDiscordRolePermission;

function seedDiscordRolePermissionsMigration(): void
{
    (require database_path('migrations/2026_12_29_120100_seed_default_discord_role_permissions.php'))->up();
}

test('the defaults go to the join workspace: owner everything, marketing team accounts, publishing and repurposes', function () {
    $workspace = workspaceOwner()->currentWorkspace;
    config(['trypost.discord_auth_join_workspace_id' => $workspace->id]);

    seedDiscordRolePermissionsMigration();

    expect($workspace->discordRolePermissions()->pluck('permissions', 'discord_role_id')->all())->toBe([
        '1532023002588254409' => ['manage_accounts', 'manage_team', 'manage_webhooks', 'manage_repurposes', 'manage_settings', 'publish_directly'],
        '1586472596419907685' => ['manage_accounts', 'manage_repurposes', 'publish_directly'],
    ])
        ->and(DiscordRole::find('1586472596419907685')->name)->toBe('Marketing Team');
});

test('the defaults never overwrite a mapping that exists', function () {
    $workspace = workspaceOwner()->currentWorkspace;
    config(['trypost.discord_auth_join_workspace_id' => $workspace->id]);
    WorkspaceDiscordRolePermission::create(['workspace_id' => $workspace->id, 'discord_role_id' => '1586472596419907685', 'permissions' => ['publish_directly']]);

    seedDiscordRolePermissionsMigration();

    expect($workspace->discordRolePermissions()->sole()->permissions)->toBe(['publish_directly']);
});

test('without a join workspace the defaults do nothing', function () {
    config(['trypost.discord_auth_join_workspace_id' => null]);

    seedDiscordRolePermissionsMigration();

    expect(WorkspaceDiscordRolePermission::count())->toBe(0);
});
