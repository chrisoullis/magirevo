<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_cooking_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_revision_id')->constrained()->cascadeOnDelete();
            $table->uuid('cooking_session_id')->nullable()->unique('cooking_records_session_unq');
            $table->foreign('cooking_session_id')
                ->references('id')
                ->on('cooking_sessions')
                ->cascadeOnDelete();
            $table->dateTime('cooked_at');
            $table->smallInteger('personal_result_rating')->nullable();
            $table->text('private_note')->nullable();
            $table->smallInteger('servings_prepared')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'recipe_id', 'cooked_at'], 'cooking_records_user_history_idx');
            $table->index(['user_id', 'cooked_at'], 'cooking_records_user_timeline_idx');
            $table->index(['recipe_id', 'cooked_at'], 'cooking_records_recipe_timeline_idx');
            $table->index(['cooking_session_id'], 'cooking_records_session_idx');
        });

        DB::statement('ALTER TABLE recipe_cooking_records ADD CONSTRAINT cooking_records_result_rating_check CHECK (personal_result_rating IS NULL OR personal_result_rating BETWEEN 1 AND 5)');
        DB::statement('ALTER TABLE recipe_cooking_records ADD CONSTRAINT cooking_records_servings_check CHECK (servings_prepared IS NULL OR servings_prepared > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_cooking_records');
    }
};
