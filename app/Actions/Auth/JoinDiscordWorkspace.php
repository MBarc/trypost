<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\Invite\AcceptInvite;
use App\Enums\Invite\Result;
use App\Models\Invite;
use App\Models\User;
use App\Models\Workspace;

class JoinDiscordWorkspace
{
    /**
     * The workspace allowed Discord members join on first sign-in
     * (DISCORD_AUTH_JOIN_WORKSPACE_ID), or null when none is set or it is gone.
     */
    public static function workspace(): ?Workspace
    {
        $workspaceId = config('trypost.discord_auth_join_workspace_id');

        return filled($workspaceId) ? Workspace::query()->find($workspaceId) : null;
    }

    /**
     * Adds a just-registered Discord member to the workspace as a plain member.
     * Goes through an accepted invite from the workspace owner, so membership,
     * the account move and the empty sign-up account are handled exactly as for
     * an emailed invite, and Settings → Members shows how they joined.
     */
    public static function execute(User $user, Workspace $workspace): Result
    {
        $invite = Invite::create([
            'account_id' => $workspace->account_id,
            'invited_by' => $workspace->user_id,
            'email' => $user->email,
            'is_admin' => false,
            'requires_approval' => false,
            'workspaces' => [$workspace->id],
        ]);

        return AcceptInvite::execute($user, $invite);
    }
}
