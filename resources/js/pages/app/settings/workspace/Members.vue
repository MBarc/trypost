<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { IconPlus } from '@tabler/icons-vue';
import { ref } from 'vue';

import DiscordRolePermissions from '@/components/app/members/DiscordRolePermissions.vue';
import UsersTab from '@/components/app/settings/UsersTab.vue';
import { Button } from '@/components/ui/button';
import { useWorkspaceAbilities } from '@/composables/app/useWorkspaceAbilities';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import type {
    DiscordRolePermissionsProps,
    WorkspaceInvitation,
    WorkspaceMember,
} from '@/types/app/members';

defineProps<{
    workspace: { id: string; name: string };
    owner: { id: string | null; name: string | null; email: string | null };
    members: WorkspaceMember[];
    invites: WorkspaceInvitation[];
    rolePermissions?: DiscordRolePermissionsProps | null;
}>();

const { canManageTeam } = useWorkspaceAbilities();
const inviteOpen = ref(false);

const openInviteDialog = (): void => {
    inviteOpen.value = true;
};
</script>

<template>
    <Head :title="$t('settings.members.title')" />

    <SettingsLayout
        :title="$t('settings.members.title')"
        :description="$t('settings.workspace.members_description')"
    >
        <template v-if="canManageTeam" #actions>
            <Button
                data-testid="invite-member-button"
                @click="openInviteDialog"
            >
                <IconPlus class="size-4" />
                {{ $t('settings.members.invite.submit') }}
            </Button>
        </template>

        <UsersTab
            v-model:invite-open="inviteOpen"
            :members="members"
            :invitations="invites"
            :owner-id="owner.id"
        />

        <DiscordRolePermissions
            v-if="rolePermissions"
            :config="rolePermissions"
        />
    </SettingsLayout>
</template>
