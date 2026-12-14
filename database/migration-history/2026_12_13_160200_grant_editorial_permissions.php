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
        foreach ([AppPermissions::EDITORIAL_EDIT, AppPermissions::EDITORIAL_REVIEW, AppPermissions::NEWSLETTER_SUBSCRIBERS, AppPermissions::NEWSLETTER_COMPOSE, AppPermissions::NEWSLETTER_APPROVE, AppPermissions::NEWSLETTER_RELEASE] as $name) {
            $permission = Permission::findOrCreate($name, 'web');
            foreach ([AppPermissions::ADMIN, AppPermissions::EDITOR] as $role) {
                if (in_array($name, AppPermissions::defaultRolePermissions()[$role], true)) {
                    Role::query()->where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
                }
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve administrative permission assignments on rollback.
    }
};
