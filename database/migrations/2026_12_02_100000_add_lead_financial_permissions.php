<?php

use App\Models\Company;
use App\Models\Module;
use App\Models\Permission;
use App\Models\PermissionRole;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Database\Migrations\Migration;

/**
 * Three permissions for lead financial assessments, kept apart from the lead
 * permissions so a role can work a lead without seeing its money.
 *
 * Only company admins are granted them here. That is deliberate and differs from
 * the usual "keep today's access" backfill: the feature ships switched off, so
 * nobody holds access today, and financial figures should reach a role by someone
 * choosing to give it (Role Permissions > Leads).
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'view_lead_financials' => 'View Lead Financials',
        'edit_lead_financials' => 'Edit Lead Financials',
        'finalise_lead_financials' => 'Finalise, Verify and Override Lead Financials',
    ];

    public function up(): void
    {
        $module = Module::where('module_name', 'leads')->first();

        if (! $module) {
            return;
        }

        $companies = Company::select('id')->get();

        foreach (self::PERMISSIONS as $name => $displayName) {
            $permission = Permission::updateOrCreate(
                ['name' => $name, 'module_id' => $module->id],
                ['display_name' => $displayName, 'allowed_permissions' => Permission::ALL_NONE, 'is_custom' => 1]
            );

            foreach ($companies as $company) {
                $role = Role::where('name', 'admin')->where('company_id', $company->id)->first();

                if ($role) {
                    PermissionRole::updateOrCreate(
                        ['permission_id' => $permission->id, 'role_id' => $role->id],
                        ['permission_type_id' => 4] // All
                    );
                }
            }

            foreach (User::allAdmins() as $adminUser) {
                UserPermission::updateOrCreate(
                    ['user_id' => $adminUser->id, 'permission_id' => $permission->id],
                    ['permission_type_id' => 4] // All
                );
            }
        }
    }

    public function down(): void
    {
        $module = Module::where('module_name', 'leads')->first();

        if (! $module) {
            return;
        }

        foreach (array_keys(self::PERMISSIONS) as $name) {
            $permission = Permission::where('name', $name)->where('module_id', $module->id)->first();

            if (! $permission) {
                continue;
            }

            PermissionRole::where('permission_id', $permission->id)->delete();
            UserPermission::where('permission_id', $permission->id)->delete();
            $permission->delete();
        }
    }
};
