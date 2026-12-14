<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_retention_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->date('raw_retained_from');
        });

        // Do not assume raw history outside the previous supported replay window is complete.
        DB::table('analytics_retention_state')->insert([
            'id' => 1,
            'raw_retained_from' => now('UTC')->subDays(max(1, (int) config('analytics.raw_retention_days')))->toDateString(),
        ]);
    }

    public function down(): void
    {
        throw new RuntimeException('Retention boundaries protect analytics history; refusing destructive rollback.');
    }
};
