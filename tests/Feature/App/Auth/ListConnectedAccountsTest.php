<?php

declare(strict_types=1);

use App\Actions\Auth\ListConnectedAccounts;
use App\Models\User;

test('lists every provider with whether the user is linked to it', function () {
    $user = User::factory()->create(['github_id' => 'gh-1', 'google_id' => null]);

    expect(ListConnectedAccounts::execute($user))->toBe([
        ['provider' => 'google', 'label' => 'Google', 'connected' => false, 'can_disconnect' => false],
        ['provider' => 'github', 'label' => 'GitHub', 'connected' => true, 'can_disconnect' => true],
        ['provider' => 'discord', 'label' => 'Discord', 'connected' => false, 'can_disconnect' => false],
    ]);
});

test('the only sign-in method of a user without a password cannot be disconnected', function () {
    $user = User::factory()->create(['password' => null, 'github_id' => 'gh-1', 'google_id' => null]);

    expect(collect(ListConnectedAccounts::execute($user))->firstWhere('provider', 'github'))
        ->toMatchArray(['connected' => true, 'can_disconnect' => false]);
});

test('a passwordless discord user can disconnect discord once another provider is linked', function () {
    $user = User::factory()->create(['password' => null, 'discord_id' => 'dc-1', 'google_id' => null, 'github_id' => null]);

    expect(collect(ListConnectedAccounts::execute($user))->firstWhere('provider', 'discord'))
        ->toMatchArray(['connected' => true, 'can_disconnect' => false]);

    $user->update(['google_id' => 'g-1']);

    expect(collect(ListConnectedAccounts::execute($user->fresh()))->firstWhere('provider', 'discord'))
        ->toMatchArray(['connected' => true, 'can_disconnect' => true]);
});
