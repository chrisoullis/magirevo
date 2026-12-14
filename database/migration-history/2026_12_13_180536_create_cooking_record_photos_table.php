<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('cooking_record_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cooking_record_id')->constrained('recipe_cooking_records')->cascadeOnDelete();
            $table->foreignId('media_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_published')->default(false);
            $table->string('moderation_status', 20)->default('pending');
            $table->text('moderation_reason')->nullable();
            $table->timestamps();

            $table->unique(['cooking_record_id', 'media_id']);
            $table->index(['is_published', 'moderation_status', 'created_at']);
        });

        DB::statement("ALTER TABLE cooking_record_photos ADD CONSTRAINT cooking_record_photos_moderation_check CHECK (moderation_status IN ('pending', 'approved', 'rejected'))");
        DB::statement("ALTER TABLE cooking_record_photos ADD CONSTRAINT cooking_record_photos_rejected_check CHECK (moderation_status <> 'rejected' OR (moderation_reason IS NOT NULL AND btrim(moderation_reason) <> ''))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cooking_record_photos');
    }
};
