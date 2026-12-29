<?php

declare(strict_types=1);

use App\Models\DiscordRole;
use App\Models\User;
use App\Models\WorkspaceDiscordRolePermission;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['trypost.self_hosted' => true]);
    enableDiscordAuth(['guild-allowed'], ['role-marketing', 'role-owner']);
    config(['trypost.discord_role_permissions' => true]);
});

test('with role permissions on, sign-in asks to read member roles even when roles do not gate it', function () {
    enableDiscordAuth(['guild-allowed']);

    $location = $this->get(route('auth.discord.redirect'))->assertRedirect()->headers->get('Location');

    expect(urldecode($location))->toContain('scope=identify email guilds guilds.members.read');
});

test('a discord login records the member roles read from discord', function () {
    $user = User::factory()->create(['email' => 'marketer@example.com', 'discord_id' => 'dc-m', 'discord_role_ids' => ['role-owner'], 'discord_roles_synced_at' => now()->subWeek()]);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-allowed/member' => Http::response(['roles' => ['role-marketing', 'role-tester']]),
    ]);
    fakeDiscordSocialite('dc-m', 'marketer@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.calendar'));

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->discord_role_ids)->toBe(['role-marketing', 'role-tester'])
        ->and($user->fresh()->discord_roles_synced_at->isToday())->toBeTrue();
});

test('a new member who joins the workspace gets the permissions of their roles at once', function () {
    $owner = workspaceOwner();
    $workspace = $owner->currentWorkspace;
    config(['trypost.discord_auth_join_workspace_id' => $workspace->id]);
    WorkspaceDiscordRolePermission::create(['workspace_id' => $workspace->id, 'discord_role_id' => 'role-marketing', 'permissions' => ['manage_accounts', 'publish_directly']]);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-allowed/member' => Http::response(['roles' => ['role-marketing']]),
    ]);
    fakeDiscordSocialite('dc-new', 'new-marketer@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect();

    $marketer = User::where('email', 'new-marketer@example.com')->sole();
    expect($marketer->discord_role_ids)->toBe(['role-marketing'])
        ->and($marketer->can('manageAccounts', $workspace))->toBeTrue()
        ->and($marketer->can('manageTeam', $workspace))->toBeFalse();
});

test('an unclear member read at login keeps the last known roles', function () {
    enableDiscordAuth(['guild-a', 'guild-b'], ['role-marketing']);
    $user = User::factory()->create(['email' => 'two@example.com', 'discord_id' => 'dc-two', 'discord_role_ids' => ['role-marketing', 'role-b'], 'discord_roles_synced_at' => now()->subDay()]);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-a/member' => Http::response(['roles' => ['role-marketing']]),
        'discord.com/api/v10/users/@me/guilds/guild-b/member' => Http::response([], 500),
    ]);
    fakeDiscordSocialite('dc-two', 'two@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.calendar'));

    expect($user->fresh()->discord_role_ids)->toBe(['role-marketing', 'role-b']);
});

test('losing the gate role still blocks sign-in and records nothing', function () {
    $user = User::factory()->create(['email' => 'gone@example.com', 'discord_id' => 'dc-gone', 'discord_role_ids' => ['role-marketing'], 'discord_roles_synced_at' => now()->subDay()]);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-allowed/member' => Http::response(['roles' => ['role-community']]),
    ]);
    fakeDiscordSocialite('dc-gone', 'gone@example.com');

    $this->get(route('auth.discord.callback'))->assertSessionHasErrors(['email' => __('auth.discord_not_member')]);

    $this->assertGuest();
    expect($user->fresh()->discord_role_ids)->toBe(['role-marketing']);
});

test('leaving the server still blocks sign-in', function () {
    User::factory()->create(['email' => 'left@example.com', 'discord_id' => 'dc-left']);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-allowed/member' => Http::response(['message' => 'Unknown Guild', 'code' => 10004], 404),
    ]);
    fakeDiscordSocialite('dc-left', 'left@example.com');

    $this->get(route('auth.discord.callback'))->assertSessionHasErrors(['email' => __('auth.discord_not_member')]);

    $this->assertGuest();
});

test('with role permissions off a login records no roles', function () {
    config(['trypost.discord_role_permissions' => false]);
    $user = User::factory()->create(['email' => 'off@example.com', 'discord_id' => 'dc-off']);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-allowed/member' => Http::response(['roles' => ['role-marketing']]),
    ]);
    fakeDiscordSocialite('dc-off', 'off@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.calendar'));

    expect($user->fresh()->discord_roles_synced_at)->toBeNull();
});

// ========================================
// Settings → Members
// ========================================

test('the members page shows each member\'s discord roles and effective permissions, and the role mapping', function () {
    $owner = workspaceOwner();
    $workspace = $owner->currentWorkspace;
    DiscordRole::create(['id' => 'role-marketing', 'guild_id' => 'guild-allowed', 'name' => 'Marketing Team', 'color' => 15277667, 'position' => 7]);
    DiscordRole::create(['id' => 'guild-allowed', 'guild_id' => 'guild-allowed', 'name' => '@everyone', 'color' => 0, 'position' => 0]);
    WorkspaceDiscordRolePermission::create(['workspace_id' => $workspace->id, 'discord_role_id' => 'role-marketing', 'permissions' => ['manage_accounts', 'publish_directly']]);
    $marketer = workspaceMember($workspace, 'approval', ['discord_id' => 'dc-m', 'discord_role_ids' => ['role-marketing', 'guild-allowed'], 'discord_roles_synced_at' => now()]);
    $override = workspaceMember($workspace, 'admin', ['discord_id' => 'dc-o', 'discord_role_ids' => [], 'discord_roles_synced_at' => now()]);

    $this->actingAs($owner)
        ->get(route('app.members'))
        ->assertInertia(fn ($page) => $page
            ->where('rolePermissions.can_edit', true)
            ->where('rolePermissions.roles', [[
                'id' => 'role-marketing',
                'name' => 'Marketing Team',
                'color' => '#e91e63',
                'synced_at' => null,
                'permissions' => ['manage_accounts', 'publish_directly'],
            ]])
            ->where('members', fn ($members) => collect($members)->firstWhere('id', $marketer->id)['discord_roles'] == [['id' => 'role-marketing', 'name' => 'Marketing Team', 'color' => '#e91e63']]
                && collect($members)->firstWhere('id', $marketer->id)['permissions'] == ['manage_accounts', 'publish_directly']
                && collect($members)->firstWhere('id', $marketer->id)['permission_source'] === 'discord_roles'
                && collect($members)->firstWhere('id', $override->id)['permission_source'] === 'admin_override'
                && collect($members)->firstWhere('id', $override->id)['is_admin'] === true));
});

test('a workspace admin saves which permissions each role grants', function () {
    $owner = workspaceOwner();
    $workspace = $owner->currentWorkspace;
    DiscordRole::create(['id' => 'role-marketing', 'guild_id' => 'guild-allowed', 'name' => 'Marketing Team', 'color' => 0, 'position' => 7]);
    DiscordRole::create(['id' => 'role-owner', 'guild_id' => 'guild-allowed', 'name' => 'Owner', 'color' => 0, 'position' => 17]);
    WorkspaceDiscordRolePermission::create(['workspace_id' => $workspace->id, 'discord_role_id' => 'role-owner', 'permissions' => ['manage_team']]);

    $this->actingAs($owner)
        ->put(route('app.members.discord-roles.update'), ['roles' => [
            'role-marketing' => ['publish_directly', 'manage_accounts'],
            'role-owner' => [],
            'role-not-in-server' => ['manage_team'],
        ]])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $mapping = $workspace->discordRolePermissions()->pluck('permissions', 'discord_role_id')->all();
    expect($mapping)->toBe(['role-marketing' => ['manage_accounts', 'publish_directly']]);
});

test('unknown permissions are rejected', function () {
    $owner = workspaceOwner();
    DiscordRole::create(['id' => 'role-marketing', 'guild_id' => 'guild-allowed', 'name' => 'Marketing Team', 'color' => 0, 'position' => 7]);

    $this->actingAs($owner)
        ->put(route('app.members.discord-roles.update'), ['roles' => ['role-marketing' => ['manage_billing']]])
        ->assertSessionHasErrors('roles.role-marketing.0');
});

test('a member without every permission cannot change the role mapping, even with manage team', function () {
    $owner = workspaceOwner();
    $workspace = $owner->currentWorkspace;
    DiscordRole::create(['id' => 'role-lead', 'guild_id' => 'guild-allowed', 'name' => 'Lead', 'color' => 0, 'position' => 9]);
    WorkspaceDiscordRolePermission::create(['workspace_id' => $workspace->id, 'discord_role_id' => 'role-lead', 'permissions' => ['manage_team']]);
    $lead = workspaceMember($workspace, 'approval', ['discord_id' => 'dc-lead', 'discord_role_ids' => ['role-lead'], 'discord_roles_synced_at' => now()]);

    $this->actingAs($lead)->get(route('app.members'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('rolePermissions.can_edit', false));

    $this->actingAs($lead)
        ->put(route('app.members.discord-roles.update'), ['roles' => ['role-lead' => ['manage_team', 'manage_settings']]])
        ->assertForbidden();

    expect($workspace->discordRolePermissions()->sole()->permissions)->toBe(['manage_team']);
});

test('with role permissions off the mapping endpoint is not there and the page has no mapping', function () {
    config(['trypost.discord_role_permissions' => false]);
    $owner = workspaceOwner();

    $this->actingAs($owner)->get(route('app.members'))
        ->assertInertia(fn ($page) => $page->where('rolePermissions', null));

    $this->actingAs($owner)
        ->put(route('app.members.discord-roles.update'), ['roles' => ['r' => []]])
        ->assertNotFound();
});
