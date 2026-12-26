<?php

declare(strict_types=1);

namespace App\Http\Middleware\App;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Closes the email and password routes (login, registration, password reset
 * and change) when PASSWORD_AUTH_ENABLED is off, so a hidden form cannot be
 * posted by hand.
 */
class EnsurePasswordAuthEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! config('trypost.password_auth_enabled')) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
