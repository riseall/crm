<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        // Reset cache Spatie Permission
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $rolesConfig = config('roles_mapping.roles', [
            'Super Admin',
            'Admin IT',
            'Marketing Insight',
            'General Manager',
            'Regional Manager',
            'Product Manager',
            'Demand Planner',
            'Senior Area Manager',
            'Area Manager',
            'Medical Representative',
            'Sales Representative',
            'Direksi',
        ]);

        foreach ($rolesConfig as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        $permissionsConfig = config('roles_mapping.permissions', []);
        foreach ($permissionsConfig as $permName => $desc) {
            Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
        }

        $matrix = config('roles_mapping.matrix', []);
        foreach ($matrix as $roleName => $perms) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->syncPermissions($perms);
            }
        }

        // Pastikan default admin user tersedia jika belum ada
        $adminNiks = [
            ['nik' => '00343', 'email' => 'qxRdD@example.com'],
            ['nik' => '00836', 'email' => 'wM0lU@example.com'],
            ['nik' => '03130', 'email' => 'q1LJH@example.com'],
        ];

        foreach ($adminNiks as $adminData) {
            $user = User::firstOrCreate(
                ['nik' => $adminData['nik']],
                [
                    'name' => 'Admin IT ' . $adminData['nik'],
                    'email' => $adminData['email'],
                    'jabatan' => 'ADMIN IT',
                    'is_active' => true,
                ]
            );

            if (! $user->hasRole('Admin IT')) {
                $user->assignRole('Admin IT');
            }
        }
    }
}
