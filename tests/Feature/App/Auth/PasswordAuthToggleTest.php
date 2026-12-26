<?php

declare(strict_types=1);

use App\Models\User;

beforeEach(fn () => config(['trypost.self_hosted' => false]));

function sharedAuthProp(string $prop): mixed
{
    return test()->get(route('login'))->assertOk()->original->getData()['page']['props'][$prop];
}

test('password sign-in is on by default and shared with the pages', function () {
    expect(config('trypost.password_auth_enabled'))->toBeTrue()
        ->and(sharedAuthProp('passwordAuthEnabled'))->toBeTrue();
});

test('with password sign-in off the login page still opens and says so', function () {
    config(['trypost.password_auth_enabled' => false]);

    expect(sharedAuthProp('passwordAuthEnabled'))->toBeFalse();
});

test('with password sign-in off a correct password is refused and nobody is logged in', function () {
    config(['trypost.password_auth_enabled' => false]);
    User::factory()->create(['email' => 'owner@example.com']);

    $this->post(route('login.store'), ['email' => 'owner@example.com', 'password' => 'password'])
        ->assertNotFound();

    $this->assertGuest();
});

test('with password sign-in on a correct password still logs in', function () {
    $user = User::factory()->create(['email' => 'owner@example.com']);

    $this->post(route('login.store'), ['email' => 'owner@example.com', 'password' => 'password']);

    $this->assertAuthenticatedAs($user);
});

test('with password sign-in off registration and password reset are closed', function (string $method, string $route, array $parameters) {
    config(['trypost.password_auth_enabled' => false]);

    $this->call($method, route($route, $parameters), ['email' => 'someone@example.com', 'password' => strongPassword(), 'password_confirmation' => strongPassword(), 'name' => 'Someone', 'token' => 'token'])
        ->assertNotFound();

    expect(User::where('email', 'someone@example.com')->exists())->toBeFalse();
})->with([
    'register page' => ['GET', 'register', []],
    'register' => ['POST', 'register.store', []],
    'forgot password page' => ['GET', 'password.request', []],
    'forgot password' => ['POST', 'password.email', []],
    'reset password page' => ['GET', 'password.reset', ['token' => 'token']],
    'reset password' => ['POST', 'password.store', []],
]);

test('with password sign-in off a signed-in user cannot set a password', function () {
    config(['trypost.password_auth_enabled' => false]);
    $user = User::factory()->create(['password' => null, 'discord_id' => 'dc-1']);

    $this->actingAs($user)
        ->put(route('app.profile.password.update'), ['password' => strongPassword(), 'password_confirmation' => strongPassword()])
        ->assertNotFound();

    expect($user->fresh()->password)->toBeNull();
});

test('with password sign-in off a password no longer counts as a way back in', function () {
    config(['trypost.password_auth_enabled' => false]);
    $user = User::factory()->create(['discord_id' => 'dc-1']);

    $this->actingAs($user)
        ->delete(route('app.profile.connected-accounts.destroy', 'discord'))
        ->assertSessionHas('flash.error');

    expect($user->fresh()->discord_id)->toBe('dc-1');
});

test('discord sign-in keeps working with password sign-in off', function () {
    config(['trypost.password_auth_enabled' => false]);
    enableDiscordAuth();
    $owner = User::factory()->create(['email' => 'owner@example.com']);
    fakeDiscordGuilds();
    fakeDiscordSocialite('dc-owner', 'owner@example.com');

    $this->get(route('auth.discord.callback'))->assertRedirect(route('app.calendar'));

    $this->assertAuthenticatedAs($owner);
    expect($owner->fresh()->discord_id)->toBe('dc-owner');
});

test('the reviews panel is shown by default and can be turned off', function () {
    expect(sharedAuthProp('authShowReviews'))->toBeTrue();

    config(['trypost.auth_show_reviews' => false]);

    expect(sharedAuthProp('authShowReviews'))->toBeFalse();
});
