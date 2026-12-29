<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { IconBrandDiscord } from '@tabler/icons-vue';

import { updateRolePermissions } from '@/actions/App/Http/Controllers/App/WorkspaceInviteController';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import type { DiscordRolePermissionsProps } from '@/types/app/members';

const props = defineProps<{ config: DiscordRolePermissionsProps }>();

const form = useForm<{ roles: Record<string, string[]> }>({
    roles: Object.fromEntries(
        props.config.roles.map((role) => [role.id, [...role.permissions]]),
    ),
});

const isChecked = (roleId: string, permission: string): boolean =>
    (form.roles[roleId] ?? []).includes(permission);

const toggle = (roleId: string, permission: string, on: boolean): void => {
    const current = new Set(form.roles[roleId] ?? []);

    if (on) {
        current.add(permission);
    } else {
        current.delete(permission);
    }

    form.roles[roleId] = props.config.permissions.filter((value) =>
        current.has(value),
    );
};

const save = (): void => {
    form.submit(updateRolePermissions(), { preserveScroll: true });
};
</script>

<template>
    <section
        class="mt-8 flex flex-col gap-4"
        data-testid="discord-role-permissions"
    >
        <div class="flex flex-col gap-1">
            <h2
                class="flex items-center gap-2 text-base font-emphasis text-foreground"
            >
                <IconBrandDiscord class="size-4" />
                {{ $t('settings.members.discord_roles.title') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('settings.members.discord_roles.description') }}
            </p>
            <p v-if="!config.can_edit" class="text-sm text-muted-foreground">
                {{ $t('settings.members.discord_roles.read_only') }}
            </p>
        </div>

        <p
            v-if="config.roles.length === 0"
            class="rounded-xl border border-border bg-card p-4 text-sm text-muted-foreground"
        >
            {{ $t('settings.members.discord_roles.empty') }}
        </p>

        <div
            v-else
            class="overflow-x-auto rounded-xl border border-border bg-card"
        >
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-border text-left">
                        <th class="p-3 font-emphasis text-foreground">
                            {{ $t('settings.members.discord_roles.role') }}
                        </th>
                        <th
                            v-for="permission in config.permissions"
                            :key="permission"
                            class="p-3 text-center text-xs font-normal text-muted-foreground"
                        >
                            {{
                                $t(
                                    `settings.members.discord_roles.permissions.${permission}`,
                                )
                            }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="role in config.roles"
                        :key="role.id"
                        class="border-b border-border last:border-b-0"
                        :data-testid="`discord-role-row-${role.id}`"
                    >
                        <td class="p-3">
                            <span class="flex items-center gap-2">
                                <span
                                    class="size-2.5 shrink-0 rounded-full bg-muted-foreground"
                                    :style="
                                        role.color
                                            ? { backgroundColor: role.color }
                                            : undefined
                                    "
                                />
                                <span class="text-foreground">{{
                                    role.name
                                }}</span>
                            </span>
                        </td>
                        <td
                            v-for="permission in config.permissions"
                            :key="permission"
                            class="p-3 text-center"
                        >
                            <Checkbox
                                :model-value="isChecked(role.id, permission)"
                                :disabled="!config.can_edit || form.processing"
                                :aria-label="`${role.name}: ${$t(`settings.members.discord_roles.permissions.${permission}`)}`"
                                @update:model-value="
                                    (value) =>
                                        toggle(
                                            role.id,
                                            permission,
                                            value === true,
                                        )
                                "
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="config.can_edit && config.roles.length > 0">
            <Button
                :disabled="form.processing || !form.isDirty"
                data-testid="discord-role-permissions-save"
                @click="save"
            >
                {{ $t('settings.members.discord_roles.save') }}
            </Button>
        </div>
    </section>
</template>
