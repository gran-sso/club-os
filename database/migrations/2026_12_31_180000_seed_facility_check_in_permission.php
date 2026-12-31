<?php

use App\Domain\Shared\Security\ClubPermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $perm = Permission::firstOrCreate(['name' => 'facilities.check_in', 'guard_name' => 'web']);

        if ($perm->wasRecentlyCreated) {
            foreach (['admin', 'manager', 'reception', 'cashier'] as $roleName) {
                $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
                if ($role && ! $role->hasPermissionTo('facilities.check_in')) {
                    $role->givePermissionTo('facilities.check_in');
                }
            }
        }

        if (method_exists(ClubPermissionRegistry::class, 'ensurePermissionsExist')) {
            ClubPermissionRegistry::ensurePermissionsExist();
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::where('name', 'facilities.check_in')->where('guard_name', 'web')->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
