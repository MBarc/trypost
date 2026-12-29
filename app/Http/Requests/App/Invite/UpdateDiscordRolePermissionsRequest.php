<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Invite;

use App\Enums\Workspace\MemberPermission;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDiscordRolePermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->user()->currentWorkspace;

        return $workspace !== null && $this->user()->can('manageRolePermissions', $workspace);
    }

    /**
     * `roles` maps a Discord role id to the permissions it grants; a role
     * left out keeps what it had, an empty list clears it.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'roles' => ['required', 'array'],
            'roles.*' => ['present', 'array'],
            'roles.*.*' => ['string', Rule::in(MemberPermission::values())],
        ];
    }
}
