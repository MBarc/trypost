<?php

declare(strict_types=1);

use App\Actions\Discord\SyncDiscordRoles;
use App\Models\DiscordRole;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    enableDiscordAuth(['guild-allowed']);
    config([
        'trypost.discord_role_permissions' => true,
        'trypost.discord_role_sync_bot_token' => 'bot-token',
    ]);
});

function discordRolesResponse(): array
{
    return [
        ['id' => 'guild-allowed', 'name' => '@everyone', 'color' => 0, 'position' => 0],
        ['id' => 'role-owner', 'name' => 'Owner', 'color' => 15277667, 'position' => 17],
        ['id' => 'role-marketing', 'name' => 'Marketing Team', 'color' => 15277667, 'position' => 7],
    ];
}

test('the sync mirrors the server roles and drops roles deleted in discord', function () {
    DiscordRole::create(['id' => 'role-gone', 'guild_id' => 'guild-allowed', 'name' => 'Gone', 'color' => 0, 'position' => 3]);
    DiscordRole::create(['id' => 'role-marketing', 'guild_id' => 'guild-allowed', 'name' => 'Old name', 'color' => 0, 'position' => 1]);
    Http::fake([
        'discord.com/api/v10/guilds/guild-allowed/roles' => Http::response(discordRolesResponse()),
    ]);

    $result = SyncDiscordRoles::execute();

    expect($result['configured'])->toBeTrue()
        ->and($result['guilds_synced'])->toBe(1)
        ->and($result['roles'])->toBe(3)
        ->and(DiscordRole::find('role-gone'))->toBeNull()
        ->and(DiscordRole::find('role-marketing')->name)->toBe('Marketing Team')
        ->and(DiscordRole::find('role-marketing')->position)->toBe(7)
        ->and(DiscordRole::query()->allowed()->pluck('name')->all())->toBe(['Owner', 'Marketing Team']);

    Http::assertSent(fn (HttpClientRequest $request): bool => str_ends_with($request->url(), '/guilds/guild-allowed/roles')
        && $request->hasHeader('Authorization', 'Bot bot-token'));
});

test('the sync refreshes the roles of every member linked to discord', function () {
    $marketer = User::factory()->create(['discord_id' => 'dc-1', 'discord_role_ids' => ['role-owner'], 'discord_roles_synced_at' => now()->subDay()]);
    $newcomer = User::factory()->create(['discord_id' => 'dc-2']);
    $unlinked = User::factory()->create(['discord_id' => null]);
    Http::fake([
        'discord.com/api/v10/guilds/guild-allowed/roles' => Http::response(discordRolesResponse()),
        'discord.com/api/v10/guilds/guild-allowed/members/dc-1' => Http::response(['roles' => ['role-marketing']]),
        'discord.com/api/v10/guilds/guild-allowed/members/dc-2' => Http::response(['roles' => []]),
    ]);

    $result = SyncDiscordRoles::execute();

    expect($result['members_synced'])->toBe(2)
        ->and($marketer->fresh()->discord_role_ids)->toBe(['role-marketing'])
        ->and($marketer->fresh()->discord_roles_synced_at->isToday())->toBeTrue()
        ->and($newcomer->fresh()->discord_role_ids)->toBe([])
        ->and($unlinked->fresh()->discord_roles_synced_at)->toBeNull();
});

test('someone who left the server loses every role', function () {
    $leaver = User::factory()->create(['discord_id' => 'dc-left', 'discord_role_ids' => ['role-owner'], 'discord_roles_synced_at' => now()->subDay()]);
    Http::fake([
        'discord.com/api/v10/guilds/guild-allowed/roles' => Http::response(discordRolesResponse()),
        'discord.com/api/v10/guilds/guild-allowed/members/dc-left' => Http::response(['message' => 'Unknown Member', 'code' => 10007], 404),
    ]);

    SyncDiscordRoles::execute();

    expect($leaver->fresh()->discord_role_ids)->toBe([]);
});

test('a member read that fails keeps their last known roles', function (int $status, array $body) {
    $synced = now()->subDay()->startOfSecond();
    $member = User::factory()->create(['discord_id' => 'dc-1', 'discord_role_ids' => ['role-marketing'], 'discord_roles_synced_at' => $synced]);
    Http::fake([
        'discord.com/api/v10/guilds/guild-allowed/roles' => Http::response(discordRolesResponse()),
        'discord.com/api/v10/guilds/guild-allowed/members/dc-1' => Http::response($body, $status),
    ]);

    $result = SyncDiscordRoles::execute();

    expect($result['members_failed'])->toBe(1)
        ->and($member->fresh()->discord_role_ids)->toBe(['role-marketing'])
        ->and($member->fresh()->discord_roles_synced_at->equalTo($synced))->toBeTrue();
})->with([
    'server error' => [500, []],
    'rate limited' => [429, ['retry_after' => 1]],
    'unauthorized bot' => [401, ['code' => 0]],
    'bot not in the server' => [404, ['message' => 'Unknown Guild', 'code' => 10004]],
]);

test('when the server roles cannot be read nothing changes, roles or members', function () {
    DiscordRole::create(['id' => 'role-marketing', 'guild_id' => 'guild-allowed', 'name' => 'Marketing Team', 'color' => 0, 'position' => 7]);
    $member = User::factory()->create(['discord_id' => 'dc-1', 'discord_role_ids' => ['role-marketing'], 'discord_roles_synced_at' => now()->subDay()]);
    Http::fake([
        'discord.com/api/v10/guilds/guild-allowed/roles' => Http::response(['message' => '401: Unauthorized'], 401),
        'discord.com/api/v10/guilds/guild-allowed/members/*' => Http::response(['roles' => []]),
    ]);

    $result = SyncDiscordRoles::execute();

    expect($result['guilds_failed'])->toBe(1)
        ->and(DiscordRole::find('role-marketing'))->not->toBeNull()
        ->and($member->fresh()->discord_role_ids)->toBe(['role-marketing']);
    Http::assertNotSent(fn (HttpClientRequest $request): bool => str_contains($request->url(), '/members/'));
});

test('a connection failure keeps everything as it was', function () {
    $member = User::factory()->create(['discord_id' => 'dc-1', 'discord_role_ids' => ['role-marketing'], 'discord_roles_synced_at' => now()->subDay()]);
    Http::fake(fn () => throw new ConnectionException('down'));

    $result = SyncDiscordRoles::execute();

    expect($result['guilds_failed'])->toBe(1)
        ->and($member->fresh()->discord_role_ids)->toBe(['role-marketing']);
});

test('without a bot token, or with role permissions off, the sync does nothing', function (array $config) {
    config($config);
    Http::fake();

    expect(SyncDiscordRoles::execute()['configured'])->toBeFalse();
    Http::assertNothingSent();
})->with([
    'no token' => [['trypost.discord_role_sync_bot_token' => null]],
    'feature off' => [['trypost.discord_role_permissions' => false]],
    'no server' => [['trypost.discord_auth_allowed_guild_ids' => []]],
]);

test('the command reports the sync and fails when a read failed', function () {
    User::factory()->create(['discord_id' => 'dc-1']);
    Http::fake([
        'discord.com/api/v10/guilds/guild-allowed/roles' => Http::response(discordRolesResponse()),
        'discord.com/api/v10/guilds/guild-allowed/members/dc-1' => Http::response([], 500),
    ]);

    $this->artisan('discord:sync-roles')
        ->expectsOutputToContain('members synced 0 (failed 1)')
        ->assertFailed();
});

test('the sync is scheduled every ten minutes', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('discord:sync-roles');
});
