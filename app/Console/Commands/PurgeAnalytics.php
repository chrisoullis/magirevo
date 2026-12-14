<?php

namespace App\Console\Commands;

use App\Models\EditorialArticle;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Models\RecipeTip;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeAnalytics extends Command
{
    protected $signature = 'analytics:purge';

    protected $description = 'Apply approved analytics retention; raw events have already been atomically aggregated';

    public function handle(): int
    {
        if (! config('analytics.retention_enabled')) {
            $this->info('Analytics retention is disabled pending deployment policy activation.');

            return self::SUCCESS;
        }
        DB::transaction(function (): void {
            DB::select('SELECT pg_advisory_xact_lock(184021911)');
            $cutoff = now('UTC')->subDays(max(1, (int) config('analytics.raw_retention_days')))->startOfDay();
            // Advance atomically with deletion; configuration changes can never move it backwards.
            $boundary = DB::table('analytics_retention_state')->where('id', 1)->value('raw_retained_from');
            if ($boundary === null) {
                throw new \RuntimeException('Analytics retention state is missing; apply its migration before purging.');
            }
            DB::table('analytics_retention_state')->where('id', 1)->where('raw_retained_from', '<', $cutoff->toDateString())
                ->update(['raw_retained_from' => $cutoff->toDateString()]);
            DB::table('analytics_events')->where('occurred_at', '<', $cutoff)->delete();
            DB::table('analytics_receipts')->where('created_at', '<', $cutoff)->delete();
            DB::table('analytics_daily_metrics')->where('metric_date', '<', now('UTC')->subMonthsNoOverflow(max(1, (int) config('analytics.aggregate_retention_months')))->toDateString())->delete();
            foreach (['analytics_events', 'analytics_daily_metrics'] as $table) {
                DB::table($table)->where('subject_type', 'article')->whereNotIn('subject_id', EditorialArticle::published()->select('id'))->delete();
                DB::table($table)->where('subject_type', 'tip')->whereNotIn('subject_id', RecipeTip::published()->withCurrentPublicRecipe()->select('id'))->delete();
                DB::table($table)->where('subject_type', 'recipe')->whereNotIn('subject_id', Recipe::query()->published()->select('recipes.id'))->delete();
                DB::table($table)->where('subject_type', 'ingredient')->whereNotIn('subject_id', Ingredient::query()->publiclyVisible('en')->select('ingredients.id')->union(Ingredient::query()->publiclyVisible('el')->select('ingredients.id')))->delete();
            }
        }, 3);
        $this->info('Analytics retention completed.');

        return self::SUCCESS;
    }
}
