<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Invite;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['trypost.self_hosted' => false]);
    enableDiscordAuth();
});

function discordInvite(string $email): Invite
{
    $account = Account::factory()->create();
    $owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $owner->id]);
    $workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $owner->id]);

    return Invite::factory()->create([
        'account_id' => $account->id,
        'invited_by' => $owner->id,
        'email' => $email,
        'workspaces' => [$workspace->id],
    ]);
}

// ========================================
// Redirect
// ========================================

test('discord redirect asks for the profile, email and server list', function () {
    $location = $this->get(route('auth.discord.redirect'))->assertRedirect()->headers->get('Location');

    expect($location)->toContain('discord.com')
        ->and(urldecode($location))->toContain('scope=identify email guilds')
        ->and(urldecode($location))->not->toContain('guilds.members.read');
});

test('discord redirect also asks to read the member roles when roles are required', function () {
    enableDiscordAuth(['guild-allowed'], ['role-marketing']);

    $location = $this->get(route('auth.discord.redirect'))->assertRedirect()->headers->get('Location');

    expect(urldecode($location))->toContain('scope=identify email guilds guilds.members.read');
});

test('discord callback without an oauth code returns to login', function () {
    $this->get(route('auth.discord.callback'))->assertRedirect(route('login'));
});

// ========================================
// Verified email
// ========================================

test('a new discord user with a verified email in the allowed server signs up with a default workspace', function () {
    fakeDiscordGuilds(['some-other-guild', 'guild-allowed']);
    fakeDiscordSocialite('dc-new', 'new-discord@example.com', name: 'New Marketer');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.welcome'));

    $user = User::where('email', 'new-discord@example.com')->sole();
    expect($user->discord_id)->toBe('dc-new')
        ->and($user->name)->toBe('New Marketer')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->workspaces()->count())->toBe(1);
    $this->assertAuthenticatedAs($user);

    Http::assertSent(fn (HttpClientRequest $request): bool => str_contains($request->url(), '/users/@me/guilds')
        && $request->hasHeader('Authorization', 'Bearer discord-user-token'));
});

test('a discord login whose email discord has not verified is refused and takes over no account', function () {
    fakeDiscordGuilds();
    $victim = User::factory()->create(['email' => 'victim@example.com', 'discord_id' => null]);
    fakeDiscordSocialite('dc-attacker', 'victim@example.com', verified: false);

    $this->get(route('auth.discord.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => __('auth.discord_email_unverified')]);

    expect($victim->fresh()->discord_id)->toBeNull();
    $this->assertGuest();
    Http::assertNothingSent();
});

test('a discord sign-up with an unverified email creates no account', function () {
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-unverified', 'unverified-discord@example.com', verified: false);

    $this->get(route('auth.discord.callback'))->assertSessionHasErrors('email');

    expect(User::where('email', 'unverified-discord@example.com')->exists())->toBeFalse();
    $this->assertGuest();
});

test('a discord login without an email is refused', function () {
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-no-email', null);

    $this->get(route('auth.discord.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => __('auth.discord_email_unverified')]);

    $this->assertGuest();
});

// ========================================
// Allowed servers
// ========================================

test('an existing user with a verified discord email in the allowed server is linked and logged in', function () {
    fakeDiscordGuilds();
    $user = User::factory()->create(['email' => 'marketer@example.com', 'email_verified_at' => null]);
    fakeDiscordSocialite('dc-marketer', 'marketer@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.calendar'));

    expect($user->fresh()->discord_id)->toBe('dc-marketer')
        ->and($user->fresh()->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
});

test('a returning discord user is found by discord id even after changing their email', function () {
    fakeDiscordGuilds();
    $user = User::factory()->create(['email' => 'old@example.com', 'discord_id' => 'dc-returning']);
    fakeDiscordSocialite('dc-returning', 'new-address@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.calendar'));

    $this->assertAuthenticatedAs($user);
    expect(User::where('email', 'new-address@example.com')->exists())->toBeFalse();
});

test('a discord user outside the allowed servers can neither sign up nor log in', function (bool $existing) {
    fakeDiscordGuilds(['some-other-guild']);
    if ($existing) {
        User::factory()->create(['email' => 'outsider@example.com', 'discord_id' => 'dc-outsider']);
    }
    fakeDiscordSocialite('dc-outsider', 'outsider@example.com');

    $this->get(route('auth.discord.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => __('auth.discord_not_member')]);

    $this->assertGuest();
    expect(User::where('email', 'outsider@example.com')->count())->toBe($existing ? 1 : 0);
})->with([
    'new user' => false,
    'existing user removed from the server' => true,
]);

test('any of several allowed servers lets a member in', function () {
    enableDiscordAuth(['guild-a', 'guild-b']);
    fakeDiscordGuilds(['guild-b']);
    fakeDiscordSocialite('dc-second-server', 'second-server@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.welcome'));

    $this->assertAuthenticated();
});

test('a discord server list error refuses the sign-in', function () {
    Http::fake(['discord.com/api/v10/users/@me/guilds?*' => Http::response(['message' => 'Unauthorized'], 401)]);
    fakeDiscordSocialite('dc-api-error', 'api-error@example.com');

    $this->get(route('auth.discord.callback'))->assertSessionHasErrors(['email' => __('auth.discord_not_member')]);

    $this->assertGuest();
});

test('discord being unreachable refuses the sign-in', function () {
    Http::fake(['discord.com/*' => Http::failedConnection()]);
    fakeDiscordSocialite('dc-unreachable', 'unreachable@example.com');

    $this->get(route('auth.discord.callback'))->assertSessionHasErrors(['email' => __('auth.discord_not_member')]);

    $this->assertGuest();
});

// ========================================
// Allowed roles
// ========================================

test('with roles required, a member holding one of them signs in', function () {
    enableDiscordAuth(['guild-allowed'], ['role-marketing', 'role-admin']);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-allowed/member' => Http::response(['roles' => ['role-everyone', 'role-marketing']]),
    ]);
    fakeDiscordSocialite('dc-role', 'role-holder@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.welcome'));

    $this->assertAuthenticated();
    Http::assertSent(fn (HttpClientRequest $request): bool => $request->hasHeader('Authorization', 'Bearer discord-user-token'));
});

test('with roles required, a member without any of them is refused', function () {
    enableDiscordAuth(['guild-allowed'], ['role-marketing']);
    $user = User::factory()->create(['email' => 'no-role@example.com', 'discord_id' => 'dc-no-role']);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-allowed/member' => Http::response(['roles' => ['role-everyone']]),
    ]);
    fakeDiscordSocialite('dc-no-role', 'no-role@example.com');

    $this->get(route('auth.discord.callback'))->assertSessionHasErrors(['email' => __('auth.discord_not_member')]);

    $this->assertGuest();
    expect($user->fresh()->discord_id)->toBe('dc-no-role');
});

test('with roles required, someone who is not in the server is refused', function () {
    enableDiscordAuth(['guild-allowed'], ['role-marketing']);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-allowed/member' => Http::response(['message' => 'Unknown Guild', 'code' => 10004], 404),
    ]);
    fakeDiscordSocialite('dc-not-in-server', 'not-in-server@example.com');

    $this->get(route('auth.discord.callback'))->assertSessionHasErrors(['email' => __('auth.discord_not_member')]);

    $this->assertGuest();
});

test('with roles required, the role may come from any allowed server', function () {
    enableDiscordAuth(['guild-a', 'guild-b'], ['role-marketing']);
    Http::fake([
        'discord.com/api/v10/users/@me/guilds/guild-a/member' => Http::response(['message' => 'Unknown Guild'], 404),
        'discord.com/api/v10/users/@me/guilds/guild-b/member' => Http::response(['roles' => ['role-marketing']]),
    ]);
    fakeDiscordSocialite('dc-guild-b', 'guild-b@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.welcome'));

    $this->assertAuthenticated();
});

// ========================================
// Invites and the registration gate (same as GitHub)
// ========================================

test('discord registration with an invite param completes it instead of creating a default workspace', function () {
    $invite = discordInvite('dc-invited@example.com');
    $this->get(route('auth.discord.redirect', ['invite' => $invite->id]));
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-invited', 'dc-invited@example.com');

    $this->get(route('auth.discord.callback'))
        ->assertRedirect(route('app.invites.show', $invite, absolute: false));

    expect(User::where('email', 'dc-invited@example.com')->sole()->workspaces()->count())->toBe(0);
});

test('discord login with a pending invite sends an existing user there instead of the calendar', function () {
    $invite = discordInvite('dc-existing-invited@example.com');
    $user = User::factory()->create(['email' => 'dc-existing-invited@example.com']);
    $this->get(route('auth.discord.redirect', ['invite' => $invite->id]));
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-existing-invited', 'dc-existing-invited@example.com');

    $this->get(route('auth.discord.callback'))
        ->assertRedirect(route('app.invites.show', $invite, absolute: false));

    $this->assertAuthenticatedAs($user);
});

test('discord registration rejects an invite issued to a different email and creates no account', function () {
    $invite = discordInvite('dc-intended@example.com');
    $this->get(route('auth.discord.redirect', ['invite' => $invite->id]));
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-wrong-email', 'dc-someone-else@example.com');

    $this->get(route('auth.discord.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    expect(User::where('email', 'dc-someone-else@example.com')->exists())->toBeFalse();
    $this->assertGuest();
});

test('discord registration 404s in self-hosted mode without an invite param', function () {
    config()->set('trypost.self_hosted', true);
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-no-invite', 'dc-no-invite@example.com');

    $this->get(route('auth.discord.callback'))->assertNotFound();

    expect(User::where('email', 'dc-no-invite@example.com')->exists())->toBeFalse();
});

test('discord registration succeeds in self-hosted mode with an invite param', function () {
    config()->set('trypost.self_hosted', true);
    $invite = discordInvite('dc-self-hosted@example.com');
    $this->get(route('auth.discord.redirect', ['invite' => $invite->id]));
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-self-hosted', 'dc-self-hosted@example.com');

    $this->get(route('auth.discord.callback'))
        ->assertRedirect(route('app.invites.show', $invite, absolute: false));

    expect(User::where('email', 'dc-self-hosted@example.com')->exists())->toBeTrue();
});

test('discord login for an existing user is never blocked by the self-hosted gate', function () {
    config()->set('trypost.self_hosted', true);
    $user = User::factory()->create(['email' => 'dc-existing-self-hosted@example.com']);
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-existing-self-hosted', 'dc-existing-self-hosted@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.calendar'));

    $this->assertAuthenticatedAs($user);
});

test('an existing user signing in with discord returns to the page that asked for the login', function () {
    $user = User::factory()->create(['email' => 'dc-deep-link@example.com']);
    $intended = route('app.insights', ['range' => '30d']);
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-deep-link', 'dc-deep-link@example.com');

    $this->withSession(['url.intended' => $intended])
        ->get(route('auth.discord.callback'))
        ->assertRedirect($intended);

    $this->assertAuthenticatedAs($user);
});
