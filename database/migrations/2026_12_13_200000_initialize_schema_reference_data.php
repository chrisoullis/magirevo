<?php

use App\Support\BaselineMigrator;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // An explicit --path bypasses Laravel's registered upgrade paths.
        if (array_diff(array_keys(BaselineMigrator::history()), DB::table('migrations')->pluck('migration')->all())) {
            throw new RuntimeException('Incomplete baseline. Run php artisan migrate without --path.');
        }

        // Only a new schema load lacks all these records. Never re-grant permissions
        // or reset retention boundaries on an installation upgraded through PHP.
        foreach (['plans', 'recipe_revision_settings', 'analytics_retention_state', 'roles', 'permissions', 'users'] as $table) {
            if (DB::table($table)->exists()) {
                return;
            }
        }

        (new RolesAndPermissionsSeeder)->run();

        $now = now();
        DB::table('plans')->insert([
            'code' => 'free',
            'is_active' => true,
            'max_personal_recipes' => 20,
            'max_active_shares_per_recipe' => 5,
            'max_storage_mb' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (['content_guard' => 'monitor', 'variation_edit_audit_since' => $now->copy()->startOfSecond()->toIso8601String()] as $key => $value) {
            DB::table('recipe_revision_settings')->insert([
                'key' => $key,
                'value' => $value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('analytics_retention_state')->insert([
            'id' => 1,
            'raw_retained_from' => now('UTC')->subDays(max(1, (int) config('analytics.raw_retention_days')))->toDateString(),
        ]);
    }

    public function down(): void
    {
        // Keep required records and any changes administrators have made to them.
    }
};
