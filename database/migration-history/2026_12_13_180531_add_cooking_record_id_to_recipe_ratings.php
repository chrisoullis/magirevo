<?php

use App\Models\RecipeCookingRecord;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('recipe_ratings', function (Blueprint $table): void {
            $table->foreignId('cooking_record_id')
                ->nullable()
                ->after('user_id')
                ->constrained('recipe_cooking_records')
                ->nullOnDelete();

            $table->index(['cooking_record_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('recipe_ratings', function (Blueprint $table): void {
            $table->dropForeignIdFor(RecipeCookingRecord::class);
            $table->dropIndex(['cooking_record_id']);
        });
    }
};
