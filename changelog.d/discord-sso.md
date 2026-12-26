### Added

- Sign in and sign up with Discord, and connect or disconnect Discord from the login settings of
  your profile. Only members of the Discord servers the install allows can use it, and when roles
  are set, only members holding one of them. Someone removed from the server can no longer sign in
  with Discord.
- **Run php artisan migrate after you upgrade.**
- **To turn Discord sign-in on, set DISCORD_AUTH_ENABLED, DISCORD_AUTH_CALLBACK and DISCORD_ALLOWED_GUILD_IDS.**

### Security

- Discord sign-in accepts only an email address that Discord has verified, so an unverified
  Discord address can never open an existing account.
