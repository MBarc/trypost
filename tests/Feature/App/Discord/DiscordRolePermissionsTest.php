<?php

declare(strict_types=1);

use App\Enums\Workspace\MemberPermission;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceDiscordRolePermission;
use App\Policies\WorkspacePolicy;
use App\Support\Workspace\MemberPermissions;

const DRP_ROLE_OWNER = 'role-owner';
const DRP_ROLE_MARKETING = 'role-marketing';
const DRP_ROLE_WEBHOOKS = 'role-webhooks';

beforeEach(function () {
    enableDiscordAuth(['guild-allowed'], [DRP_ROLE_MARKETING, DRP_ROLE_OWNER]);
    config(['trypost.discord_role_permissions' => true, 'admin.emails' => []]);

    $this->owner = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id]);
    $this->workspace->members()->attach($this->owner->id, membershipPivot('admin'));

    WorkspaceDiscordRolePermission::create(['workspace_id' => $this->workspace->id, 'discord_role_id' => DRP_ROLE_OWNER, 'permissions' => MemberPermission::values()]);
    WorkspaceDiscordRolePermission::create(['workspace_id' => $this->workspace->id, 'discord_role_id' => DRP_ROLE_MARKETING, 'permissions' => ['manage_accounts', 'publish_directly', 'manage_repurposes']]);
    WorkspaceDiscordRolePermission::create(['workspace_id' => $this->workspace->id, 'discord_role_id' => DRP_ROLE_WEBHOOKS, 'permissions' => ['manage_webhooks']]);

    $this->policy = new WorkspacePolicy;
});

/**
 * A member of the workspace with these Discord roles already read.
 *
 * @param  list<string>|null  $roleIds  null: roles never read
 */
function discordMember(Workspace $workspace, ?array $roleIds, string $access = 'approval', array $attributes = []): User
{
    return workspaceMember($workspace, $access, [
        'discord_id' => 'dc-'.fake()->unique()->numerify('########'),
        'discord_role_ids' => $roleIds,
        'discord_roles_synced_at' => $roleIds === null ? null : now(),
        ...$attributes,
    ]);
}

/**
 * @return array<string, bool>
 */
function workspaceAbilities(WorkspacePolicy $policy, User $user, Workspace $workspace): array
{
    return [
        'manageAccounts' => $policy->manageAccounts($user, $workspace),
        'manageTeam' => $policy->manageTeam($user, $workspace),
        'inviteMember' => $policy->inviteMember($user, $workspace),
        'manageWebhooks' => $policy->manageWebhooks($user, $workspace),
        'manageRepurposes' => $policy->manageRepurposes($user, $workspace),
        'update' => $policy->update($user, $workspace),
        'publishDirectly' => $policy->publishDirectly($user, $workspace),
        'approvePosts' => $policy->approvePosts($user, $workspace),
        'manageRolePermissions' => $policy->manageRolePermissions($user, $workspace),
        'manageBilling' => $policy->manageBilling($user, $workspace),
    ];
}

test('a marketing team member connects accounts, publishes directly and manages repurposes, nothing else', function () {
    $member = discordMember($this->workspace, ['role-everyone', DRP_ROLE_MARKETING]);

    expect(workspaceAbilities($this->policy, $member, $this->workspace))->toBe([
        'manageAccounts' => true,
        'manageTeam' => false,
        'inviteMember' => false,
        'manageWebhooks' => false,
        'manageRepurposes' => true,
        'update' => false,
        'publishDirectly' => true,
        'approvePosts' => true,
        'manageRolePermissions' => false,
        'manageBilling' => false,
    ])
        ->and($member->requiresApprovalIn($this->workspace))->toBeFalse()
        ->and($member->isWorkspaceAdmin($this->workspace))->toBeFalse();
});

test('permissions are the union of every role the member holds', function () {
    $member = discordMember($this->workspace, [DRP_ROLE_MARKETING, DRP_ROLE_WEBHOOKS]);

    expect($member->accessIn($this->workspace)['permissions'])
        ->toBe(['manage_accounts', 'manage_webhooks', 'manage_repurposes', 'publish_directly']);
});

test('the discord owner role has every permission but billing stays with the account owner', function () {
    $member = discordMember($this->workspace, [DRP_ROLE_OWNER]);

    $abilities = workspaceAbilities($this->policy, $member, $this->workspace);

    expect($abilities['manageBilling'])->toBeFalse()
        ->and(collect($abilities)->except('manageBilling')->every(fn (bool $allowed): bool => $allowed))->toBeTrue()
        ->and($member->isWorkspaceAdmin($this->workspace))->toBeTrue();
});

test('a member whose roles map to nothing can only draft, and posts need approval', function (array $roleIds) {
    $member = discordMember($this->workspace, $roleIds, access: 'member');

    $abilities = workspaceAbilities($this->policy, $member, $this->workspace);

    expect(collect($abilities)->filter()->keys()->all())->toBe([])
        ->and($member->requiresApprovalIn($this->workspace))->toBeTrue()
        ->and($this->policy->createPost($member, $this->workspace))->toBeTrue();
})->with([
    'no roles' => [[]],
    'unmapped role' => [['role-community']],
]);

test('the mapping is per workspace: a role mapped elsewhere grants nothing here', function () {
    $other = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id]);
    WorkspaceDiscordRolePermission::create(['workspace_id' => $other->id, 'discord_role_id' => 'role-other', 'permissions' => MemberPermission::values()]);

    $member = discordMember($this->workspace, ['role-other']);

    expect($member->accessIn($this->workspace)['permissions'])->toBe([]);
});

test('unknown permission values stored in a mapping are ignored', function () {
    WorkspaceDiscordRolePermission::create(['workspace_id' => $this->workspace->id, 'discord_role_id' => 'role-odd', 'permissions' => ['manage_billing', 'everything', 'manage_team']]);

    $member = discordMember($this->workspace, ['role-odd']);

    expect($member->accessIn($this->workspace)['permissions'])->toBe(['manage_team'])
        ->and($this->policy->manageBilling($member, $this->workspace))->toBeFalse();
});

test('the account owner has every permission whatever their discord roles', function () {
    $this->owner->update(['discord_id' => 'dc-owner', 'discord_role_ids' => [], 'discord_roles_synced_at' => now()]);

    $access = $this->owner->fresh()->permissionsThrough($this->workspace, null);

    expect($access['permissions'])->toBe(MemberPermission::values())
        ->and($access['source'])->toBe(MemberPermissions::SOURCE_OWNER)
        ->and($this->policy->manageBilling($this->owner->fresh(), $this->workspace))->toBeTrue();
});

test('a site admin from ADMIN_EMAILS who is a member has every permission', function () {
    config(['admin.emails' => ['site-admin@example.com']]);
    $member = discordMember($this->workspace, [], attributes: ['email' => 'Site-Admin@example.com']);

    expect($member->accessIn($this->workspace)['permissions'])->toBe(MemberPermission::values())
        ->and($member->isWorkspaceAdmin($this->workspace))->toBeTrue()
        ->and($this->policy->manageBilling($member, $this->workspace))->toBeFalse();
});

test('a site admin who is not a member of the workspace gets nothing in it', function () {
    config(['admin.emails' => ['site-admin@example.com']]);
    $outsider = workspaceOutsider($this->workspace);
    $outsider->update(['email' => 'site-admin@example.com']);

    expect($outsider->fresh()->accessIn($this->workspace)['permissions'])->toBe([]);
});

test('the admin override on the membership grants every permission and is reported as such', function () {
    $member = discordMember($this->workspace, ['role-community'], access: 'admin');

    $access = $member->permissionsThrough($this->workspace, $this->workspace->members()->whereKey($member->id)->first()->pivot);

    expect($access['permissions'])->toBe(MemberPermission::values())
        ->and($access['source'])->toBe(MemberPermissions::SOURCE_OVERRIDE)
        ->and($this->policy->manageRolePermissions($member, $this->workspace))->toBeTrue();
});

test('a member whose roles were never read keeps the membership settings', function (string $access, array $expected) {
    $member = discordMember($this->workspace, null, access: $access);

    expect($member->accessIn($this->workspace)['permissions'])->toBe($expected);
})->with([
    'publishes directly' => ['member', ['manage_repurposes', 'publish_directly']],
    'needs approval' => ['approval', []],
]);

test('with role permissions off the membership settings decide, as upstream', function () {
    config(['trypost.discord_role_permissions' => false]);
    $member = discordMember($this->workspace, [DRP_ROLE_OWNER], access: 'approval');

    expect($member->accessIn($this->workspace)['permissions'])->toBe([])
        ->and($member->requiresApprovalIn($this->workspace))->toBeTrue()
        ->and($this->policy->manageAccounts($member, $this->workspace))->toBeFalse();
});

test('losing a role in discord takes its permissions away at the next read', function () {
    $member = discordMember($this->workspace, [DRP_ROLE_MARKETING]);
    expect($this->policy->manageAccounts($member, $this->workspace))->toBeTrue();

    $member->update(['discord_role_ids' => [], 'discord_roles_synced_at' => now()]);

    expect($this->policy->manageAccounts($member->fresh(), $this->workspace))->toBeFalse()
        ->and($member->fresh()->requiresApprovalIn($this->workspace))->toBeTrue();
});

test('approvers include members whose roles let them publish directly', function () {
    $marketer = discordMember($this->workspace, [DRP_ROLE_MARKETING]);
    $drafter = discordMember($this->workspace, ['role-community'], access: 'member');

    $approverIds = $this->workspace->approvers()->pluck('id')->all();

    expect($approverIds)->toContain($marketer->id)
        ->and($approverIds)->not->toContain($drafter->id);
});

test('the shared workspace access prop carries the resolved permissions', function () {
    $member = discordMember($this->workspace, [DRP_ROLE_MARKETING]);

    $this->actingAs($member)
        ->get(route('app.calendar'))
        ->assertInertia(fn ($page) => $page
            ->where('auth.currentWorkspace.is_admin', false)
            ->where('auth.currentWorkspace.requires_approval', false)
            ->where('auth.currentWorkspace.permissions', ['manage_accounts', 'manage_repurposes', 'publish_directly']));
});
