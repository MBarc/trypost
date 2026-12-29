import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Capability flags for the current workspace, mirroring the backend
 * `WorkspacePolicy` abilities. Reads `auth.currentWorkspace`, whose
 * `permissions` list is resolved on the server (owner, admin override,
 * Discord roles or membership settings).
 */
export const useWorkspaceAbilities = () => {
    const page = usePage();

    const workspace = computed(() => page.props.auth?.currentWorkspace ?? null);
    const isOwner = computed(() => workspace.value?.is_owner === true);
    const isAdmin = computed(
        () => isOwner.value || workspace.value?.is_admin === true,
    );
    const has = (permission: string) =>
        computed(
            () =>
                isAdmin.value ||
                (workspace.value?.permissions ?? []).includes(permission),
        );

    const requiresApproval = computed(
        () => !isOwner.value && workspace.value?.requires_approval === true,
    );
    const canPublishDirectly = computed(
        () => workspace.value !== null && !requiresApproval.value,
    );
    const canCreatePost = computed(() => workspace.value !== null);
    const canManageSettings = has('manage_settings');
    const canManageTeam = has('manage_team');

    return {
        isOwner,
        isAdmin,
        canManageWorkspace: canManageSettings,
        canManageSettings,
        canPublishDirectly,
        canApprove: canPublishDirectly,
        requiresApproval,
        canCreatePost,
        canManageRepurposes: has('manage_repurposes'),
        canManageAccounts: has('manage_accounts'),
        canManageWebhooks: has('manage_webhooks'),
        canManageTeam,
        canManageBilling: isOwner,
        canCreateWorkspace: isOwner,
    };
};
