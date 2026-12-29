<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\JoinDiscordWorkspace;
use App\Actions\Auth\VerifyDiscordMembership;
use App\Actions\Discord\SyncDiscordRoles;
use App\Actions\Invite\SettleAfterInvite;
use App\Actions\User\CreateUser;
use App\Enums\Auth\SocialAuthProvider;
use App\Http\Controllers\Auth\Concerns\PreservesAttributionParameters;
use App\Http\Controllers\Auth\Concerns\PreservesInvite;
use App\Http\Controllers\Auth\Concerns\PreservesSignupPreferences;
use App\Http\Controllers\Controller;
use App\Models\Invite;
use App\Models\User;
use App\Support\Workspace\MemberPermissions;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

/**
 * Discord login/signup (driver `discord-auth`). Separate from DiscordController,
 * which authorizes the shared bot into a server to connect it as a channel.
 *
 * Every guest sign-in, new or returning, needs a Discord-verified email (accounts
 * are linked by email) and membership of an allowed server, so removing someone
 * from the server removes their access.
 */
class DiscordAuthController extends Controller
{
    use PreservesAttributionParameters, PreservesInvite, PreservesSignupPreferences;

    public function redirect(Request $request): RedirectResponse
    {
        abort_unless(SocialAuthProvider::Discord->isEnabled(), 404);

        $this->storeAttributionParameters($request);
        $this->storeInvite($request);
        $this->storeSignupPreferences($request);

        return Socialite::driver('discord-auth')
            ->scopes(VerifyDiscordMembership::scopes())
            ->redirect();
    }

    public function callback(): RedirectResponse
    {
        abort_unless(SocialAuthProvider::Discord->isEnabled(), 404);

        try {
            /** @var SocialiteUser $discordUser */
            $discordUser = Socialite::driver('discord-auth')->user();
        } catch (\Exception) {
            return redirect()->route('login');
        }

        // `guest` middleware gates login/signup; `auth` gates the settings connect flow.
        if (Auth::check()) {
            return $this->connectToCurrentUser(Auth::user(), (string) $discordUser->getId());
        }

        if (! $discordUser->getEmail() || data_get($discordUser->getRaw(), 'verified') !== true) {
            return redirect()->route('login')->withErrors([
                'email' => __('auth.discord_email_unverified'),
            ]);
        }

        $membership = VerifyDiscordMembership::check((string) $discordUser->token);

        if (! $membership['allowed']) {
            return redirect()->route('login')->withErrors([
                'email' => __('auth.discord_not_member'),
            ]);
        }

        $user = User::where('discord_id', (string) $discordUser->getId())
            ->orWhere('email', $discordUser->getEmail())
            ->first();

        $redirect = $user
            ? $this->loginExistingUser($user, (string) $discordUser->getId())
            : $this->registerNewUser($discordUser);

        $this->recordRoles(Auth::user(), $membership['role_ids']);

        return $redirect;
    }

    /**
     * Stores the member's Discord roles read at this login, which decide
     * their permissions when Discord role permissions are on. An unclear read
     * (null) keeps the last known roles.
     *
     * @param  list<string>|null  $roleIds
     */
    private function recordRoles(?User $user, ?array $roleIds): void
    {
        if ($user === null || $roleIds === null || ! MemberPermissions::enabled() || blank($user->discord_id)) {
            return;
        }

        SyncDiscordRoles::store($user, $roleIds);
    }

    private function connectToCurrentUser(User $user, string $discordId): RedirectResponse
    {
        $existing = User::where('discord_id', $discordId)
            ->where('id', '!=', $user->id)
            ->first();

        if ($existing) {
            return redirect()->route('app.profile.edit', ['tab' => 'login'])
                ->with('flash.error', __('settings.profile.providers.flash_already_linked', ['provider' => 'Discord']));
        }

        if ($user->discord_id !== $discordId) {
            $user->update(['discord_id' => $discordId]);
        }

        return redirect()->route('app.profile.edit', ['tab' => 'login'])
            ->with('flash.success', __('settings.profile.providers.flash_connected', ['provider' => 'Discord']));
    }

    private function loginExistingUser(User $user, string $discordId): RedirectResponse
    {
        if (! $user->discord_id) {
            $user->update(['discord_id' => $discordId]);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        Auth::login($user, remember: true);

        $this->retrieveAttributionParameters();
        $this->retrieveSignupPreferences();

        if ($invite = Invite::fromId($this->retrieveInvite())) {
            return redirect()->route('app.invites.show', $invite);
        }

        return redirect()->intended(route('app.calendar'));
    }

    /**
     * Registers like GitHub (an invite, or open sign-up when not self-hosted).
     * With DISCORD_AUTH_JOIN_WORKSPACE_ID set, a member of an allowed server
     * needs no invite: they join that workspace, since being in the server is
     * what admits them.
     */
    private function registerNewUser(SocialiteUser $discordUser): RedirectResponse
    {
        $joinWorkspace = JoinDiscordWorkspace::workspace();

        $invite = $joinWorkspace
            ? Invite::fromId($this->retrieveInvite())
            : $this->resolveInviteForRegistration();

        if ($redirect = $this->inviteEmailMismatchRedirect($invite, $discordUser->getEmail())) {
            return $redirect;
        }

        $attributionParameters = $this->retrieveAttributionParameters();
        $preferences = $this->retrieveSignupPreferences();

        $joinsWorkspace = $invite === null && $joinWorkspace !== null;

        $user = CreateUser::execute([
            'name' => data_get($discordUser->getRaw(), 'global_name') ?? $discordUser->getName() ?? explode('@', $discordUser->getEmail())[0],
            'email' => $discordUser->getEmail(),
            'discord_id' => (string) $discordUser->getId(),
            'email_verified_at' => now(),
            'is_invite' => $invite !== null || $joinsWorkspace,
            'registration_ip' => request()->ip(),
            'locale' => data_get($preferences, 'locale'),
            'timezone' => data_get($preferences, 'timezone'),
            'week_starts_on' => data_get($preferences, 'week_starts_on'),
            'time_format' => data_get($preferences, 'time_format'),
        ], $attributionParameters);

        event(new Registered($user));

        Auth::login($user, remember: true);

        if ($invite) {
            return redirect()->route('app.invites.show', $invite);
        }

        if ($joinsWorkspace) {
            $result = JoinDiscordWorkspace::execute($user, $joinWorkspace);

            return SettleAfterInvite::flashAndRedirect($user, $result->flashBanner(), $result->flashStyle());
        }

        return redirect()->route('app.welcome');
    }
}
