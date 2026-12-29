<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Mirror of the allowed Discord servers' roles, refreshed by discord:sync-roles.
        Schema::create('discord_roles', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('guild_id')->index();
            $table->string('name');
            $table->unsignedInteger('color')->default(0);
            $table->integer('position')->default(0);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        // What holding a Discord role allows in one workspace. No foreign key to
        // discord_roles: a sync that drops a role must not lose its mapping.
        Schema::create('workspace_discord_role_permissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('discord_role_id');
            $table->json('permissions');
            $table->timestamps();

            $table->unique(['workspace_id', 'discord_role_id']);
        });

        // The member's role ids in the allowed servers, last known. Null means
        // never read, so the membership pivot still decides.
        Schema::table('users', function (Blueprint $table): void {
            $table->json('discord_role_ids')->nullable()->after('discord_id');
            $table->timestamp('discord_roles_synced_at')->nullable()->after('discord_role_ids');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['discord_role_ids', 'discord_roles_synced_at']);
        });

        Schema::dropIfExists('workspace_discord_role_permissions');
        Schema::dropIfExists('discord_roles');
    }
};
