<?php

declare(strict_types=1);

namespace App\Models\Traits;

use App\Enums\Workspace\MemberPermission;
use App\Models\Workspace;
use App\Support\Workspace\MemberPermissions;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;

trait HasWorkspace
{
    /**
     * Get all workspaces the user belongs to (as owner or member).
     */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'user_workspace')
            ->withTimestamps();
    }

    /**
     * Get the user's current workspace.
     */
    public function currentWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'current_workspace_id');
    }

    /**
     * Switch to a different workspace.
     */
    public function switchWorkspace(Workspace $workspace): void
    {
        $this->update(['current_workspace_id' => $workspace->id]);
    }

    /**
     * Check if user belongs to a workspace on their current account.
     */
    public function belongsToWorkspace(Workspace $workspace): bool
    {
        if ($workspace->account_id !== $this->account_id) {
            return false;
        }

        return $this->workspaces()->where('workspaces.id', $workspace->id)->exists();
    }

    /**
     * Workspaces the user can use on their current account (never cross-account).
     *
     * @return BelongsToMany<Workspace, $this>
     */
    public function accountWorkspaces(): BelongsToMany
    {
        return $this->workspaces()
            ->where('workspaces.account_id', $this->account_id);
    }

    /**
     * Get the count of workspaces the user owns.
     */
    public function ownedWorkspacesCount(): int
    {
        return Workspace::where('user_id', $this->id)->count();
    }

    /**
     * The workspace limit never applies self-hosted, nor to the first workspace.
     */
    public function workspaceLimitApplies(): bool
    {
        return ! config('trypost.self_hosted') && $this->ownedWorkspacesCount() > 0;
    }

    /**
     * The account already holds as many workspaces as its plan allows.
     */
    public function atWorkspaceLimit(): bool
    {
        return $this->workspaceLimitApplies() && $this->account?->canCreateWorkspace() === false;
    }

    /**
     * The account owner always manages every workspace of the account.
     */
    public function ownsAccountOf(Workspace $workspace): bool
    {
        return $workspace->account_id === $this->account_id && $this->isAccountOwner();
    }

    /**
     * The user's access to the workspace from one membership read. What each
     * flag means is decided in MemberPermissions: the owner and admins have
     * every permission, members get theirs from Discord roles or the pivot.
     * Users outside the workspace get no access and are never gated.
     *
     * @return array{is_owner: bool, is_admin: bool, requires_approval: bool, permissions: list<string>}
     */
    public function accessIn(Workspace $workspace): array
    {
        $access = $this->permissionsThrough($workspace, $this->ownsAccountOf($workspace) ? null : $this->workspacePivot($workspace));

        return [
            'is_owner' => $access['is_owner'],
            'is_admin' => $access['is_admin'],
            'requires_approval' => $access['requires_approval'],
            'permissions' => $access['permissions'],
        ];
    }

    /**
     * Full access resolution (with where it came from) for an already-loaded
     * membership pivot; null when the user is not a member.
     *
     * @return array{is_owner: bool, is_admin: bool, requires_approval: bool, permissions: list<string>, source: string}
     */
    public function permissionsThrough(Workspace $workspace, ?Pivot $pivot): array
    {
        return MemberPermissions::resolve($this, $workspace, $pivot);
    }

    public function hasWorkspacePermission(Workspace $workspace, MemberPermission $permission): bool
    {
        return in_array($permission->value, $this->accessIn($workspace)['permissions'], true);
    }

    public function isWorkspaceAdmin(Workspace $workspace): bool
    {
        return $this->accessIn($workspace)['is_admin'];
    }

    public function requiresApprovalIn(Workspace $workspace): bool
    {
        return $this->accessIn($workspace)['requires_approval'];
    }

    public function canPublishDirectlyIn(Workspace $workspace): bool
    {
        return $this->hasWorkspacePermission($workspace, MemberPermission::PublishDirectly);
    }

    /**
     * The direct-publishing rule for an already-loaded membership pivot.
     */
    public function publishesDirectlyThrough(Workspace $workspace, ?Pivot $pivot): bool
    {
        return in_array(MemberPermission::PublishDirectly->value, $this->permissionsThrough($workspace, $pivot)['permissions'], true);
    }

    private function workspacePivot(Workspace $workspace): ?Pivot
    {
        if ($workspace->account_id !== $this->account_id) {
            return null;
        }

        return $workspace->members()->where('users.id', $this->id)->first()?->pivot;
    }
}
