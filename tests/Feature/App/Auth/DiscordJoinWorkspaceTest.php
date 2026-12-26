<?php

declare(strict_types=1);

use App\Models\Invite;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    config(['trypost.self_hosted' => true]);
    enableDiscordAuth();
});

test('a new member of the allowed server joins the configured workspace without an invite', function () {
    $owner = workspaceOwner();
    $workspace = $owner->currentWorkspace;
    config(['trypost.discord_auth_join_workspace_id' => $workspace->id]);
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-marketer', 'marketer@example.com', name: 'Marketer');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.calendar'));

    $marketer = User::where('email', 'marketer@example.com')->sole();
    expect($marketer->account_id)->toBe($owner->account_id)
        ->and($marketer->current_workspace_id)->toBe($workspace->id)
        ->and($marketer->workspaces()->count())->toBe(1);

    $membership = $workspace->members()->where('users.id', $marketer->id)->sole()->pivot;
    expect((bool) $membership->is_admin)->toBeFalse();
    expect(Invite::where('email', 'marketer@example.com')->sole()->accepted_at)->not->toBeNull();
    $this->assertAuthenticatedAs($marketer);
});

test('without a join workspace a self-hosted discord sign-up still needs an invite', function () {
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-no-invite', 'no-invite@example.com');

    $this->get(route('auth.discord.callback'))->assertNotFound();

    expect(User::where('email', 'no-invite@example.com')->exists())->toBeFalse();
});

test('someone outside the allowed server does not join the workspace', function () {
    $owner = workspaceOwner();
    config(['trypost.discord_auth_join_workspace_id' => $owner->currentWorkspace->id]);
    fakeDiscordGuilds(['other-guild']);
    fakeDiscordSocialite('dc-outsider', 'outsider@example.com');

    $this->get(route('auth.discord.callback'))->assertSessionHasErrors('email');

    expect(User::where('email', 'outsider@example.com')->exists())->toBeFalse();
});

test('the link command attaches a discord id to an account', function () {
    $user = User::factory()->create(['email' => 'owner@example.com', 'discord_id' => null]);

    expect(Artisan::call('auth:link-discord', ['email' => 'owner@example.com', 'discord_id' => '123456789012345678']))->toBe(0);

    expect($user->fresh()->discord_id)->toBe('123456789012345678');
});

test('the link command refuses an id held by another account unless moved', function () {
    $other = User::factory()->create(['discord_id' => '123456789012345678']);
    $user = User::factory()->create(['email' => 'owner@example.com']);

    expect(Artisan::call('auth:link-discord', ['email' => 'owner@example.com', 'discord_id' => '123456789012345678']))->toBe(1);
    expect($user->fresh()->discord_id)->toBeNull();

    expect(Artisan::call('auth:link-discord', ['email' => 'owner@example.com', 'discord_id' => '123456789012345678', '--move' => true]))->toBe(0);
    expect($user->fresh()->discord_id)->toBe('123456789012345678')
        ->and($other->fresh()->discord_id)->toBeNull();
});

test('the link command rejects an unknown email or a non-numeric id', function () {
    User::factory()->create(['email' => 'owner@example.com']);

    expect(Artisan::call('auth:link-discord', ['email' => 'nobody@example.com', 'discord_id' => '1']))->toBe(1);
    expect(Artisan::call('auth:link-discord', ['email' => 'owner@example.com', 'discord_id' => 'abc']))->toBe(1);
});
