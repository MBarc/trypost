<?php

declare(strict_types=1);

namespace App\Enums\Workspace;

/**
 * What a workspace member may do, granted through their Discord roles
 * (see App\Support\Workspace\MemberPermissions). Billing is not here: it
 * stays with the account owner.
 */
enum MemberPermission: string
{
    case ManageAccounts = 'manage_accounts';
    case ManageTeam = 'manage_team';
    case ManageWebhooks = 'manage_webhooks';
    case ManageRepurposes = 'manage_repurposes';
    case ManageSettings = 'manage_settings';
    case PublishDirectly = 'publish_directly';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $permission): string => $permission->value, self::cases());
    }

    /**
     * Keeps only known permission values, in enum order, without duplicates.
     *
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    public static function normalize(iterable $values): array
    {
        $given = collect($values)->map(fn (mixed $value): string => (string) $value)->all();

        return array_values(array_filter(self::values(), fn (string $value): bool => in_array($value, $given, true)));
    }
}
