<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What holding one Discord role allows in one workspace.
 *
 * @property string $workspace_id
 * @property string $discord_role_id
 * @property list<string> $permissions
 */
class WorkspaceDiscordRolePermission extends Model
{
    use HasUuids;

    protected $fillable = ['workspace_id', 'discord_role_id', 'permissions'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
