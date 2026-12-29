<?php

declare(strict_types=1);

use App\Enums\SocialAccount\Platform;

test('a platform without a client id is offered as not set up yet', function () {
    config(['services.tiktok.client_id' => null]);

    $tiktok = collect(Platform::connectableOptions())->firstWhere('value', Platform::TikTok->value);

    expect($tiktok['configured'])->toBeFalse()
        ->and(Platform::TikTok->isConfigured())->toBeFalse();
});

test('a platform with a client id can be connected', function () {
    config(['services.tiktok.client_id' => 'tiktok-client-key']);

    $tiktok = collect(Platform::connectableOptions())->firstWhere('value', Platform::TikTok->value);

    expect($tiktok['configured'])->toBeTrue();
});

test('bluesky and mastodon need no client id', function (Platform $platform) {
    expect($platform->isConfigured())->toBeTrue();
})->with([Platform::Bluesky, Platform::Mastodon]);

test('telegram needs its bot token', function () {
    config(['trypost.platforms.telegram.bot_token' => null]);
    expect(Platform::Telegram->isConfigured())->toBeFalse();

    config(['trypost.platforms.telegram.bot_token' => 'bot']);
    expect(Platform::Telegram->isConfigured())->toBeTrue();
});

test('the unified instagram card is set up when either variant is', function () {
    config(['services.instagram.client_id' => null, 'services.facebook.client_id' => 'fb-app']);

    $instagram = collect(Platform::connectableOptions())->firstWhere('value', Platform::Instagram->value);

    expect($instagram['configured'])->toBeTrue();

    config(['services.facebook.client_id' => null]);

    $instagram = collect(Platform::connectableOptions())->firstWhere('value', Platform::Instagram->value);

    expect($instagram['configured'])->toBeFalse();
});

test('the tiktok connect redirect carries the configured client key and callback', function () {
    config([
        'services.tiktok.client_id' => 'awon-test-key',
        'services.tiktok.client_secret' => 'secret',
        'services.tiktok.redirect' => 'https://socialmanager.example.com/accounts/tiktok/callback',
    ]);
    $owner = workspaceOwner();

    $response = $this->actingAs($owner)->get(route('app.social.tiktok.connect'));

    $location = (string) ($response->headers->get('X-Inertia-Location') ?? $response->headers->get('Location'));
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect(parse_url($location, PHP_URL_HOST))->toBe('www.tiktok.com')
        ->and($query['client_key'] ?? null)->toBe('awon-test-key')
        ->and($query['redirect_uri'] ?? null)->toBe('https://socialmanager.example.com/accounts/tiktok/callback');
});
