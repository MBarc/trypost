<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Workspace\MemberPermission;
use App\Models\User;
use App\Models\Workspace;

class WorkspacePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Workspace $workspace): bool
    {
        return $this->canAccess($user, $workspace);
    }

    public function create(User $user): bool
    {
        return $user->isAccountOwner();
    }

    public function update(User $user, Workspace $workspace): bool
    {
        return $this->has($user, $workspace, MemberPermission::ManageSettings);
    }

    public function delete(User $user, Workspace $workspace): bool
    {
        return $this->isOwner($user, $workspace);
    }

    public function restore(User $user, Workspace $workspace): bool
    {
        return $this->isOwner($user, $workspace);
    }

    public function forceDelete(User $user, Workspace $workspace): bool
    {
        return $this->isOwner($user, $workspace);
    }

    public function manageTeam(User $user, Workspace $workspace): bool
    {
        return $this->has($user, $workspace, MemberPermission::ManageTeam);
    }

    /**
     * Editing which Discord role grants what needs every permission (owner,
     * admin override or an all-permission role), so a partial role can never
     * widen itself.
     */
    public function manageRolePermissions(User $user, Workspace $workspace): bool
    {
        return $this->isAdmin($user, $workspace);
    }

    public function manageAccounts(User $user, Workspace $workspace): bool
    {
        return $this->has($user, $workspace, MemberPermission::ManageAccounts);
    }

    public function manageWebhooks(User $user, Workspace $workspace): bool
    {
        return $this->has($user, $workspace, MemberPermission::ManageWebhooks);
    }

    public function manageRepurposes(User $user, Workspace $workspace): bool
    {
        return $this->has($user, $workspace, MemberPermission::ManageRepurposes);
    }

    /**
     * Every member may write posts; whether they reach the queue directly is
     * decided by `publishDirectly`.
     */
    public function createPost(User $user, Workspace $workspace): bool
    {
        return $this->canAccess($user, $workspace);
    }

    public function publishDirectly(User $user, Workspace $workspace): bool
    {
        return $this->canAccess($user, $workspace) && $user->canPublishDirectlyIn($workspace);
    }

    public function approvePosts(User $user, Workspace $workspace): bool
    {
        return $this->publishDirectly($user, $workspace);
    }

    public function inviteMember(User $user, Workspace $workspace): bool
    {
        return $this->has($user, $workspace, MemberPermission::ManageTeam);
    }

    public function manageBilling(User $user, Workspace $workspace): bool
    {
        return $this->isOwner($user, $workspace);
    }

    private function isOwner(User $user, Workspace $workspace): bool
    {
        return $user->ownsAccountOf($workspace);
    }

    private function isAdmin(User $user, Workspace $workspace): bool
    {
        return $user->isWorkspaceAdmin($workspace);
    }

    /**
     * Permissions are resolved in one place, App\Support\Workspace\MemberPermissions.
     */
    private function has(User $user, Workspace $workspace, MemberPermission $permission): bool
    {
        return $user->hasWorkspacePermission($workspace, $permission);
    }

    private function canAccess(User $user, Workspace $workspace): bool
    {
        if ($workspace->account_id !== $user->account_id) {
            return false;
        }

        if ($user->isAccountOwner()) {
            return true;
        }

        return $workspace->members()->where('user_id', $user->id)->exists();
    }
}
