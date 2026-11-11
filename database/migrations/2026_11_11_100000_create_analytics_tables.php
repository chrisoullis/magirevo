<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_events', function (Blueprint $table): void {
            $table->id();
            $table->char('dedup_key', 64)->unique();
            $table->string('metric_code', 64);
            $table->string('subject_type', 16)->default('feature');
            $table->unsignedBigInteger('subject_id')->default(0);
            $table->unsignedBigInteger('recipe_revision_id')->nullable();
            $table->string('method', 16)->default('');
            $table->string('locale', 2);
            $table->timestampTz('occurred_at');
            $table->index(['occurred_at', 'metric_code']);
            $table->index(['subject_type', 'subject_id']);
        });
        Schema::create('analytics_daily_metrics', function (Blueprint $table): void {
            $table->id();
            $table->date('metric_date');
            $table->string('metric_code', 64);
            $table->string('subject_type', 16)->default('feature');
            $table->unsignedBigInteger('subject_id')->default(0);
            $table->string('method', 16)->default('');
            $table->string('locale', 2)->default('');
            $table->unsignedBigInteger('event_count')->default(0);
            $table->unique(['metric_date', 'metric_code', 'subject_type', 'subject_id', 'method', 'locale'], 'analytics_dimensions_unique');
            $table->index(['metric_code', 'metric_date']);
        });
        // Opaque replay receipts only: no operational resource or actor identifier.
        Schema::create('analytics_receipts', function (Blueprint $table): void {
            $table->char('dedup_key', 64)->primary();
            $table->timestampTz('created_at')->index();
        });
    }

    public function down(): void
    {
        foreach (['analytics_receipts', 'analytics_daily_metrics', 'analytics_events'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Analytics history exists; refusing destructive rollback.');
            }
        }
        Schema::dropIfExists('analytics_receipts');
        Schema::dropIfExists('analytics_daily_metrics');
        Schema::dropIfExists('analytics_events');
    }
};
