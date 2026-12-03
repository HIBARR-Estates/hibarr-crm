<?php

namespace App\Services\FinancialAssessment;

use Illuminate\Support\Facades\DB;

/**
 * Gives the lead financial permissions to everyone who already has the lead permission they
 * stand in for, so rolling the feature out changes nothing about who can work a lead:
 *
 *   view_lead_financials      <- anyone with view_lead
 *   edit_lead_financials      <- anyone with edit_lead
 *   finalise_lead_financials  <- anyone with edit_lead (finalising used to need only edit access)
 *
 * "Has" means any level except none (all, added, owned, both). The financial permissions are
 * all-or-none; the lead permission's own level (which leads) still applies on top of them.
 * Roles and individual users are handled alike. A row that already exists is never changed,
 * so an admin's explicit choice survives a re-run. Plain table queries only, so it can run
 * from a migration without depending on the models.
 */
class LeadFinancialPermissionBackfill
{
    private const ALL = 4;

    private const NONE = 5;

    /** new permission => the lead permission it follows */
    public const FOLLOWS = [
        LeadFinancialAccess::VIEW => 'view_lead',
        LeadFinancialAccess::EDIT => 'edit_lead',
        LeadFinancialAccess::FINALISE => 'edit_lead',
    ];

    /** @return array{roles: int, users: int} rows granted */
    public function run(): array
    {
        $granted = ['roles' => 0, 'users' => 0];

        foreach (self::FOLLOWS as $new => $source) {
            $newId = DB::table('permissions')->where('name', $new)->value('id');
            $sourceId = DB::table('permissions')->where('name', $source)->value('id');

            if ($newId === null || $sourceId === null) {
                continue;
            }

            $granted['roles'] += $this->grantRoles((int) $newId, (int) $sourceId);
            $granted['users'] += $this->grantUsers((int) $newId, (int) $sourceId);
        }

        return $granted;
    }

    private function grantRoles(int $newId, int $sourceId): int
    {
        $roleIds = DB::table('permission_role')
            ->where('permission_id', $sourceId)->where('permission_type_id', '!=', self::NONE)
            ->pluck('role_id')->all();

        $have = DB::table('permission_role')->where('permission_id', $newId)->pluck('role_id')->all();
        $rows = array_map(
            fn ($roleId) => ['permission_id' => $newId, 'role_id' => $roleId, 'permission_type_id' => self::ALL],
            array_values(array_diff($roleIds, $have)),
        );

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('permission_role')->insert($chunk);
        }

        return count($rows);
    }

    private function grantUsers(int $newId, int $sourceId): int
    {
        $userIds = DB::table('user_permissions')
            ->where('permission_id', $sourceId)->where('permission_type_id', '!=', self::NONE)
            ->pluck('user_id')->all();

        $have = DB::table('user_permissions')->where('permission_id', $newId)->pluck('user_id')->all();
        $now = now();
        $rows = array_map(
            fn ($userId) => [
                'user_id' => $userId, 'permission_id' => $newId, 'permission_type_id' => self::ALL,
                'created_at' => $now, 'updated_at' => $now,
            ],
            array_values(array_diff($userIds, $have)),
        );

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('user_permissions')->insert($chunk);
        }

        return count($rows);
    }
}
