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
        Schema::create('recipe_rating_replies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recipe_rating_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('reply_text');
            $table->string('status', 20)->default('published');
            $table->text('moderation_reason')->nullable();
            $table->timestamps();

            $table->index(['recipe_rating_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        DB::statement("ALTER TABLE recipe_rating_replies ADD CONSTRAINT recipe_rating_replies_status_check CHECK (status IN ('published', 'pending', 'rejected'))");
        DB::statement("ALTER TABLE recipe_rating_replies ADD CONSTRAINT recipe_rating_replies_rejected_reason_check CHECK (status <> 'rejected' OR (moderation_reason IS NOT NULL AND btrim(moderation_reason) <> ''))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('recipe_rating_replies');
    }
};
