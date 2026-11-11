<?php

use App\Support\AppPermissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([AppPermissions::ANALYTICS_VIEW, AppPermissions::ANALYTICS_EXPORT] as $name) {
            $permission = Permission::findOrCreate($name, 'web');
            Role::query()->where('name', AppPermissions::ADMIN)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep assigned abilities on rollback; removal is a separate administrative decision.
    }
};
