<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meal_plan_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meal_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('week_start');
            $table->string('locale', 2);
            $table->string('timezone', 64)->default('UTC');
            $table->jsonb('snapshot_payload');
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('last_accessed_at')->nullable();
            $table->unsignedInteger('access_count')->default(0);
            $table->timestampsTz();
            $table->index('meal_plan_id');
            $table->index('created_by');
            $table->index(['expires_at', 'revoked_at']);
        });

    }

    public function down(): void
    {
        if (Schema::hasTable('meal_plan_shares') && DB::table('meal_plan_shares')->exists()) {
            throw new RuntimeException('Meal plan share history exists; refusing to drop it.');
        }

        Schema::dropIfExists('meal_plan_shares');
    }
};
