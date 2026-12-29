export interface MemberAccess {
    is_admin: boolean;
    requires_approval: boolean;
}

export interface DiscordRoleBadge {
    id: string;
    name: string;
    color: string | null;
}

export interface WorkspaceMember extends MemberAccess {
    id: string;
    name: string;
    email: string;
    photo_url: string | null;
    discord_roles?: DiscordRoleBadge[];
    discord_roles_synced_at?: string | null;
    permissions?: string[];
    permission_source?: string;
}

export interface DiscordRolePermissionRow extends DiscordRoleBadge {
    synced_at: string | null;
    permissions: string[];
}

export interface DiscordRolePermissionsProps {
    can_edit: boolean;
    permissions: string[];
    roles: DiscordRolePermissionRow[];
}

export interface WorkspaceInvitation extends MemberAccess {
    id: string;
    email: string;
}

export const memberAccessLabelKey = (
    access: MemberAccess & {
        permissions?: string[];
        permission_source?: string;
    },
    isOwner = false,
): string => {
    if (isOwner) {
        return 'settings.members.roles.owner';
    }

    // Discord roles decide: label what they add up to, not the stored flags.
    if (access.permission_source === 'discord_roles' && access.permissions) {
        if (access.permissions.length === 6) {
            return 'settings.members.roles.admin';
        }

        return access.permissions.includes('publish_directly')
            ? 'settings.members.roles.member'
            : 'settings.members.access.needs_approval';
    }

    if (access.is_admin) {
        return 'settings.members.roles.admin';
    }

    return access.requires_approval
        ? 'settings.members.access.needs_approval'
        : 'settings.members.roles.member';
};
