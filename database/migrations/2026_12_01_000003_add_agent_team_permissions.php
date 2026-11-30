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
 * Adds manage_agent_teams and manage_lead_relationship_managers for existing companies.
 *
 * New companies get these from Module::MODULE_LIST via ModulePermissionSeeder;
 * this file only backfills companies that already ran that seeder.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'manage_agent_teams',
        'manage_lead_relationship_managers',
    ];

    /** Roles that get the permission by default. */
    private const ROLES = ['admin', 'sales-manager', 'leadership'];

    public function up(): void
    {
        $module = Module::where('module_name', 'leads')->first();

        if (is_null($module)) {
            return;
        }

        foreach (self::PERMISSIONS as $permissionName) {
            $permission = Permission::firstOrCreate(
                ['name' => $permissionName],
                [
                    'display_name' => ucwords(str_replace('_', ' ', $permissionName)),
                    'is_custom' => 1,
                    'module_id' => $module->id,
                    'allowed_permissions' => Permission::ALL_NONE,
                ]
            );

            foreach (Company::select('id')->get() as $company) {
                $roles = Role::where('company_id', $company->id)
                    ->whereIn('name', self::ROLES)
                    ->with('users')
                    ->get();

                foreach ($roles as $role) {
                    PermissionRole::firstOrCreate([
                        'permission_id' => $permission->id,
                        'role_id' => $role->id,
                    ], [
                        'permission_type_id' => 4, // All
                    ]);

                    foreach ($role->users as $member) {
                        UserPermission::firstOrCreate([
                            'user_id' => $member->id,
                            'permission_id' => $permission->id,
                        ], [
                            'permission_type_id' => 4, // All
                        ]);
                    }
                }
            }

            foreach (User::allAdmins() as $admin) {
                UserPermission::firstOrCreate([
                    'user_id' => $admin->id,
                    'permission_id' => $permission->id,
                ], [
                    'permission_type_id' => 4, // All
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::PERMISSIONS as $permissionName) {
            $permission = Permission::where('name', $permissionName)->first();

            if (is_null($permission)) {
                continue;
            }

            PermissionRole::where('permission_id', $permission->id)->delete();
            UserPermission::where('permission_id', $permission->id)->delete();
            $permission->delete();
        }
    }
};
