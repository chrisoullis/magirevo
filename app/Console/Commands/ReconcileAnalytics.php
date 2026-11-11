<?php

namespace App\Console\Commands;

use App\Support\AnalyticsVocabulary;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReconcileAnalytics extends Command
{
    protected $signature = 'analytics:reconcile {date : Complete retained UTC date (YYYY-MM-DD)}';

    protected $description = 'Rebuild retained product aggregates from raw events, preserving operational totals';

    public function handle(): int
    {
        $date = $this->argument('date');
        if (! is_string($date) || Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']])->fails()
            || $date < now('UTC')->subDays(max(1, (int) config('analytics.raw_retention_days')))->toDateString() || $date > now('UTC')->toDateString()) {
            $this->error('Date must be within the complete retained raw-event window.');

            return self::FAILURE;
        }
        $reconciled = DB::transaction(function () use ($date): bool {
            DB::select('SELECT pg_advisory_xact_lock(184021911)');
            $boundary = DB::table('analytics_retention_state')->where('id', 1)->value('raw_retained_from');
            if ($boundary === null || $date < $boundary) {
                return false;
            }
            DB::table('analytics_daily_metrics')->where('metric_date', $date)->whereNotIn('metric_code', AnalyticsVocabulary::OPERATIONAL)->delete();
            $rows = DB::table('analytics_events')->where('occurred_at', '>=', $date.' 00:00:00+00')->where('occurred_at', '<', CarbonImmutable::parse($date, 'UTC')->addDay())
                ->selectRaw('?::date AS metric_date, metric_code, subject_type, subject_id, method, locale, COUNT(*) AS event_count', [$date])
                ->groupBy('metric_code', 'subject_type', 'subject_id', 'method', 'locale')->get();
            foreach ($rows as $row) {
                DB::table('analytics_daily_metrics')->insert((array) $row);
            }

            return true;
        }, 3);
        if (! $reconciled) {
            $this->error('Raw history before the persisted retention boundary is incomplete; aggregates were preserved.');

            return self::FAILURE;
        }
        $this->info('Product aggregates reconciled (UTC).');

        return self::SUCCESS;
    }
}
