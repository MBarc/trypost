<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\AccessToken\RevokeWorkspaceApiKeys;
use App\Actions\Invite\CreateInvite;
use App\Actions\Invite\DeleteInvite;
use App\Actions\Invite\RemoveMember;
use App\Enums\Workspace\MemberPermission;
use App\Http\Requests\App\Invite\StoreWorkspaceInviteRequest;
use App\Http\Requests\App\Invite\UpdateDiscordRolePermissionsRequest;
use App\Http\Requests\App\Invite\UpdateWorkspaceMemberRequest;
use App\Models\DiscordRole;
use App\Models\Invite;
use App\Models\User;
use App\Support\Workspace\MemberPermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class WorkspaceInviteController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $workspace = $request->user()->currentWorkspace;

        $this->authorize('manageTeam', $workspace);

        $rolePermissionsEnabled = MemberPermissions::enabled();
        $roles = $rolePermissionsEnabled ? DiscordRole::query()->allowed()->get()->keyBy('id') : collect();

        return Inertia::render('app/settings/workspace/Members', [
            'workspace' => $workspace,
            'invites' => $workspace->invites()
                ->latest()
                ->get(),
            'members' => $workspace->members()
                ->get()
                ->map(function (User $member) use ($workspace, $roles, $rolePermissionsEnabled): array {
                    $access = $member->permissionsThrough($workspace, $member->pivot);

                    return [
                        'id' => $member->id,
                        'name' => $member->name,
                        'email' => $member->email,
                        'photo_url' => $member->photo_url,
                        'is_admin' => (bool) $member->pivot->is_admin,
                        'requires_approval' => (bool) $member->pivot->requires_approval,
                        ...($rolePermissionsEnabled ? [
                            'discord_roles' => collect((array) $member->discord_role_ids)
                                ->map(fn (mixed $id): ?DiscordRole => $roles->get((string) $id))
                                ->filter()
                                ->sortByDesc('position')
                                ->map(fn (DiscordRole $role): array => ['id' => $role->id, 'name' => $role->name, 'color' => $role->hexColor()])
                                ->values(),
                            'discord_roles_synced_at' => $member->discord_roles_synced_at?->toIso8601String(),
                        ] : []),
                        'permissions' => $access['permissions'],
                        'permission_source' => $access['source'],
                    ];
                }),
            'rolePermissions' => $rolePermissionsEnabled ? [
                'can_edit' => $request->user()->can('manageRolePermissions', $workspace),
                'permissions' => MemberPermission::values(),
                'roles' => $roles->values()->map(fn (DiscordRole $role): array => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'color' => $role->hexColor(),
                    'synced_at' => $role->synced_at?->toIso8601String(),
                    'permissions' => MemberPermission::normalize(
                        (array) $workspace->discordRolePermissions->firstWhere('discord_role_id', $role->id)?->permissions
                    ),
                ]),
            ] : null,
            'owner' => [
                'id' => $workspace->account?->owner?->id,
                'name' => $workspace->account?->owner?->name,
                'email' => $workspace->account?->owner?->email,
            ],
        ]);
    }

    /**
     * Saves which permissions each Discord role grants in this workspace.
     */
    public function updateRolePermissions(UpdateDiscordRolePermissionsRequest $request): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;

        abort_unless(MemberPermissions::enabled(), Response::HTTP_NOT_FOUND);
        $this->authorize('manageRolePermissions', $workspace);

        $known = DiscordRole::query()->allowed()->pluck('id')->all();

        foreach ((array) $request->validated('roles') as $roleId => $permissions) {
            $roleId = (string) $roleId;

            if (! in_array($roleId, $known, true)) {
                continue;
            }

            $permissions = MemberPermission::normalize((array) $permissions);

            if ($permissions === []) {
                $workspace->discordRolePermissions()->where('discord_role_id', $roleId)->delete();

                continue;
            }

            $workspace->discordRolePermissions()->updateOrCreate(
                ['discord_role_id' => $roleId],
                ['permissions' => $permissions],
            );
        }

        session()->flash('flash.banner', __('settings.members.discord_roles.saved'));
        session()->flash('flash.bannerStyle', 'success');

        return back();
    }

    public function store(StoreWorkspaceInviteRequest $request): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;

        $this->authorize('inviteMember', $workspace);

        $existingInvite = $workspace->invites()
            ->forEmail($request->email)
            ->first();

        if ($existingInvite) {
            return back()->withErrors([
                'email' => __('settings.members.errors.invite_exists'),
            ]);
        }

        // Accounts are closed: a user always belongs to exactly one account.
        // Block invites to an email already registered, or two accounts would
        // hold the same person. Employees use a dedicated work email instead.
        if (User::query()->whereLike('email', addcslashes($request->email, '%_\\'))->exists()) {
            return back()->withErrors([
                'email' => __('settings.members.errors.email_belongs_to_account'),
            ]);
        }

        CreateInvite::execute($workspace, [...$request->validated(), ...$request->memberAccess()]);

        session()->flash('flash.banner', __('settings.members.flash.invite_sent'));
        session()->flash('flash.bannerStyle', 'success');

        return back();
    }

    public function destroy(Request $request, Invite $invite): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;

        $this->authorize('manageTeam', $workspace);

        if ($invite->account_id !== $workspace->account_id) {
            abort(Response::HTTP_NOT_FOUND);
        }

        DeleteInvite::execute($invite);

        session()->flash('flash.banner', __('settings.members.flash.invite_deleted'));
        session()->flash('flash.bannerStyle', 'success');

        return back();
    }

    public function removeMember(Request $request, string $userId): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;

        $this->authorize('manageTeam', $workspace);

        if ($userId === $request->user()->id) {
            return back()->withErrors(['member' => __('settings.members.errors.cannot_remove_self')]);
        }

        if ($userId === $workspace->account?->owner_id) {
            return back()->withErrors(['member' => __('settings.members.errors.cannot_remove_owner')]);
        }

        RemoveMember::execute($workspace, $userId);

        session()->flash('flash.banner', __('settings.members.flash.member_removed'));
        session()->flash('flash.bannerStyle', 'success');

        return back();
    }

    public function updateMember(UpdateWorkspaceMemberRequest $request, string $userId): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;

        if ($userId === $request->user()->id) {
            return back()->withErrors(['is_admin' => __('settings.members.errors.cannot_change_own_access')]);
        }

        if ($userId === $workspace->account?->owner_id) {
            return back()->withErrors(['is_admin' => __('settings.members.errors.cannot_change_owner_access')]);
        }

        $workspace->members()->findOrFail($userId);

        $access = $request->memberAccess();

        $workspace->members()->updateExistingPivot($userId, $access);

        RevokeWorkspaceApiKeys::forUserUnlessAdmin($userId, $workspace, $access['is_admin']);

        return back();
    }
}
