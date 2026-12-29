<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_test/urls', fn (): array => [
        'asset' => asset('build/assets/app.js'),
        'url' => url('/calendar'),
    ])->name('test.urls');

    Route::getRoutes()->refreshNameLookups();
});

/**
 * A request from a proxy that is not in TRUSTED_PROXIES: its
 * X-Forwarded-Proto is ignored, so the request itself looks like plain http.
 */
function httpsAppUrlFromUntrustedProxy(object $test, string $appUrl): array
{
    config(['app.url' => $appUrl, 'trustedproxy.proxies' => '192.168.4.61']);
    app()->getProvider(AppServiceProvider::class)->configureUrlScheme();

    return $test->withServerVariables(['REMOTE_ADDR' => '192.168.4.62'])
        ->withHeader('X-Forwarded-Proto', 'https')
        ->get('http://social.example/_test/urls')
        ->assertSuccessful()
        ->json();
}

test('an https app url writes https asset and page urls behind an untrusted proxy', function () {
    $urls = httpsAppUrlFromUntrustedProxy($this, 'https://social.example');

    expect($urls['asset'])->toBe('https://social.example/build/assets/app.js')
        ->and($urls['url'])->toBe('https://social.example/calendar');
});

test('an http app url keeps the request scheme', function () {
    $urls = httpsAppUrlFromUntrustedProxy($this, 'http://social.example');

    // Also shows the untrusted proxy's X-Forwarded-Proto is ignored, so the
    // https case above passes only because of the forced scheme.
    expect($urls['asset'])->toBe('http://social.example/build/assets/app.js')
        ->and($urls['url'])->toBe('http://social.example/calendar');
});
