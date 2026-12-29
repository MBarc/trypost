<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A role of an allowed Discord server, mirrored by discord:sync-roles.
 *
 * @property string $id
 * @property string $guild_id
 * @property string $name
 * @property int $color
 * @property int $position
 */
class DiscordRole extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'guild_id', 'name', 'color', 'position', 'synced_at'];

    protected function casts(): array
    {
        return [
            'color' => 'integer',
            'position' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * Roles of the configured servers, highest first like Discord lists them.
     * The @everyone role (its id is the server's id) is left out.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAllowed(Builder $query): Builder
    {
        $guildIds = (array) config('trypost.discord_auth_allowed_guild_ids');

        return $query->whereIn('guild_id', $guildIds)
            ->whereNotIn('id', $guildIds)
            ->orderByDesc('position')
            ->orderBy('name');
    }

    public function hexColor(): ?string
    {
        return $this->color > 0 ? sprintf('#%06x', $this->color) : null;
    }
}
