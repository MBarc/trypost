<?php

declare(strict_types=1);

use App\Enums\Auth\SocialAuthProvider;

test('social auth provider has values and labels', function () {
    expect(SocialAuthProvider::Google->value)->toBe('google');
    expect(SocialAuthProvider::Google->label())->toBe('Google');

    expect(SocialAuthProvider::GitHub->value)->toBe('github');
    expect(SocialAuthProvider::GitHub->label())->toBe('GitHub');

    expect(SocialAuthProvider::Discord->value)->toBe('discord');
    expect(SocialAuthProvider::Discord->label())->toBe('Discord');
});

test('isEnabled reflects the matching config key', function () {
    config(['trypost.google_auth_enabled' => true, 'trypost.github_auth_enabled' => false]);

    expect(SocialAuthProvider::Google->isEnabled())->toBeTrue();
    expect(SocialAuthProvider::GitHub->isEnabled())->toBeFalse();
});

test('tryFrom returns null for an unknown provider', function () {
    expect(SocialAuthProvider::tryFrom('twitter'))->toBeNull();
});

test('discord is enabled only with at least one allowed server', function (bool $enabled, array $guildIds, bool $expected) {
    config(['trypost.discord_auth_enabled' => $enabled, 'trypost.discord_auth_allowed_guild_ids' => $guildIds]);

    expect(SocialAuthProvider::Discord->isEnabled())->toBe($expected);
})->with([
    'enabled with a server' => [true, ['guild-1'], true],
    'enabled without a server fails closed' => [true, [], false],
    'disabled with a server' => [false, ['guild-1'], false],
]);
