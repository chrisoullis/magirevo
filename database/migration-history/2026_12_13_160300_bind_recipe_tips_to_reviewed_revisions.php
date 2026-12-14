<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipe_tip_links', function (Blueprint $table): void {
            $table->foreignId('recipe_revision_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recipe_tip_links', fn (Blueprint $table) => $table->dropConstrainedForeignId('recipe_revision_id'));
    }
};
