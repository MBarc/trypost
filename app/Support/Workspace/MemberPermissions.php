<?php

declare(strict_types=1);

namespace App\Support\Workspace;

use App\Enums\Workspace\MemberPermission;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceDiscordRolePermission;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * The one place that decides what a user may do in a workspace.
 *
 * - The account owner, and anyone in ADMIN_EMAILS who is a member, has every
 *   permission. So does a member whose `is_admin` pivot flag is set (the
 *   "admin override" in Settings → Members).
 * - With Discord role permissions on, a member whose Discord roles are known
 *   gets the union of the permissions mapped to those roles in this workspace.
 *   Roles are the last ones read (login or discord:sync-roles); a failed read
 *   never changes them, and an unknown or unmapped role grants nothing.
 * - Otherwise the membership pivot decides as upstream does: a member who
 *   does not need approval publishes directly and manages repurposes.
 *
 * Billing is not a permission here; it stays with the account owner.
 */
final class MemberPermissions
{
    public const string SOURCE_OWNER = 'owner';

    public const string SOURCE_ADMIN_EMAIL = 'admin_email';

    public const string SOURCE_OVERRIDE = 'admin_override';

    public const string SOURCE_DISCORD_ROLES = 'discord_roles';

    public const string SOURCE_MEMBERSHIP = 'membership';

    public const string SOURCE_NONE = 'none';

    public static function enabled(): bool
    {
        return (bool) config('trypost.discord_role_permissions')
            && (array) config('trypost.discord_auth_allowed_guild_ids') !== [];
    }

    /**
     * Whether this user's permissions come from their Discord roles.
     */
    public static function usesDiscordRoles(User $user): bool
    {
        return self::enabled()
            && filled($user->discord_id)
            && $user->discord_roles_synced_at !== null;
    }

    /**
     * @param  Pivot|null  $pivot  The user's membership pivot, null when not a member.
     * @return array{is_owner: bool, is_admin: bool, requires_approval: bool, permissions: list<string>, source: string}
     */
    public static function resolve(User $user, Workspace $workspace, ?Pivot $pivot): array
    {
        if ($user->ownsAccountOf($workspace)) {
            return self::all(isOwner: true, source: self::SOURCE_OWNER);
        }

        if ($pivot === null || $workspace->account_id !== $user->account_id) {
            return self::result([], self::SOURCE_NONE, isMember: false);
        }

        if ($user->canAccessAdmin()) {
            return self::all(isOwner: false, source: self::SOURCE_ADMIN_EMAIL);
        }

        if ((bool) $pivot->is_admin) {
            return self::all(isOwner: false, source: self::SOURCE_OVERRIDE);
        }

        if (self::usesDiscordRoles($user)) {
            return self::result(self::fromDiscordRoles($workspace, (array) $user->discord_role_ids), self::SOURCE_DISCORD_ROLES, isMember: true);
        }

        $legacy = (bool) $pivot->requires_approval
            ? []
            : [MemberPermission::ManageRepurposes->value, MemberPermission::PublishDirectly->value];

        return self::result($legacy, self::SOURCE_MEMBERSHIP, isMember: true);
    }

    /**
     * The union of the permissions mapped to these roles in the workspace.
     *
     * @param  array<mixed>  $roleIds
     * @return list<string>
     */
    public static function fromDiscordRoles(Workspace $workspace, array $roleIds): array
    {
        $roleIds = array_values(array_filter(array_map(fn (mixed $id): string => (string) $id, $roleIds), 'filled'));

        if ($roleIds === []) {
            return [];
        }

        return MemberPermission::normalize(
            WorkspaceDiscordRolePermission::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('discord_role_id', $roleIds)
                ->pluck('permissions')
                ->flatten()
        );
    }

    /**
     * @return array{is_owner: bool, is_admin: bool, requires_approval: bool, permissions: list<string>, source: string}
     */
    private static function all(bool $isOwner, string $source): array
    {
        return [
            'is_owner' => $isOwner,
            'is_admin' => true,
            'requires_approval' => false,
            'permissions' => MemberPermission::values(),
            'source' => $source,
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @return array{is_owner: bool, is_admin: bool, requires_approval: bool, permissions: list<string>, source: string}
     */
    private static function result(array $permissions, string $source, bool $isMember): array
    {
        $permissions = MemberPermission::normalize($permissions);

        return [
            'is_owner' => false,
            // "Admin" means every permission; a partial set stays a member.
            'is_admin' => $isMember && count($permissions) === count(MemberPermission::cases()),
            'requires_approval' => $isMember && ! in_array(MemberPermission::PublishDirectly->value, $permissions, true),
            'permissions' => $permissions,
            'source' => $source,
        ];
    }
}
