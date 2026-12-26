<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Invite;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Log;

beforeEach(fn () => config()->set('trypost.self_hosted', false));

function discordAuthEnabledProp(string $route): mixed
{
    return test()->get(route($route))->assertOk()->original->getData()['page']['props']['discordAuthEnabled'];
}

test('login page shares discord auth enabled prop as false when disabled', function () {
    config(['trypost.discord_auth_enabled' => false, 'trypost.discord_auth_allowed_guild_ids' => ['guild-allowed']]);

    expect(discordAuthEnabledProp('login'))->toBeFalse();
});

test('login page shares discord auth enabled prop as true when enabled with an allowed server', function () {
    enableDiscordAuth();

    expect(discordAuthEnabledProp('login'))->toBeTrue();
});

test('register page shares discord auth enabled prop', function () {
    enableDiscordAuth();

    expect(discordAuthEnabledProp('register'))->toBeTrue();
});

test('discord auth redirect route exists', function () {
    enableDiscordAuth();

    $this->get(route('auth.discord.redirect'))->assertRedirect();
});

test('discord auth redirect and callback 404 when discord auth is disabled', function () {
    config(['trypost.discord_auth_enabled' => false, 'trypost.discord_auth_allowed_guild_ids' => ['guild-allowed']]);

    $this->get(route('auth.discord.redirect'))->assertNotFound();
    $this->get(route('auth.discord.callback'))->assertNotFound();
});

test('discord auth callback route exists', function () {
    enableDiscordAuth();

    $this->get(route('auth.discord.callback'))->assertRedirect(route('login'));
});

test('discord auth enabled without an allowed server fails closed and logs why', function () {
    enableDiscordAuth(guildIds: []);
    Log::spy();

    expect(discordAuthEnabledProp('login'))->toBeFalse();
    $this->get(route('auth.discord.redirect'))->assertNotFound();
    $this->get(route('auth.discord.callback'))->assertNotFound();
    $this->actingAs(User::factory()->create())
        ->get(route('app.profile.connected-accounts.connect', 'discord'))
        ->assertNotFound();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'DISCORD_ALLOWED_GUILD_IDS'))
        ->atLeast()->once();
});

test('register page still shares discord auth enabled prop when self_hosted (via pending invite)', function () {
    config()->set('trypost.self_hosted', true);
    enableDiscordAuth();

    $account = Account::factory()->create();
    $owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $owner->id]);
    $workspace = Workspace::factory()->create([
        'account_id' => $account->id,
        'user_id' => $owner->id,
    ]);
    $invite = Invite::factory()->create([
        'account_id' => $account->id,
        'invited_by' => $owner->id,
        'workspaces' => [$workspace->id],
    ]);

    $response = $this
        ->withSession(['pending_invite_id' => $invite->id])
        ->get(route('register'));

    $response->assertOk();
    $page = $response->original->getData()['page'];
    expect($page['props']['discordAuthEnabled'])->toBeTrue();
});
