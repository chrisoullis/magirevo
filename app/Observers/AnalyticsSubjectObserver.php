<?php

namespace App\Observers;

use App\Models\Ingredient;
use App\Models\Recipe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Content erasure is independent of collection flags; existing operational audits remain untouched. */
class AnalyticsSubjectObserver
{
    public function deleted(Recipe|Ingredient $subject): void
    {
        $this->erase($subject);
    }

    public function updated(Recipe|Ingredient $subject): void
    {
        $withdrawn = $subject instanceof Recipe
            ? $subject->wasChanged(['status', 'visibility']) && ($subject->status !== 'published' || $subject->visibility->value !== 'public')
            : $subject->wasChanged('is_active') && ! $subject->is_active;
        if ($withdrawn) {
            $this->erase($subject);
        }
    }

    private function erase(Recipe|Ingredient $subject): void
    {
        $type = $subject instanceof Recipe ? 'recipe' : 'ingredient';
        $id = $subject->getKey();
        DB::afterCommit(function () use ($type, $id): void {
            try {
                DB::transaction(function () use ($type, $id): void {
                    DB::select('SELECT pg_advisory_xact_lock(184021911)');
                    foreach (['analytics_events', 'analytics_daily_metrics'] as $table) {
                        DB::table($table)->where('subject_type', $type)->where('subject_id', $id)->delete();
                    }
                }, 3);
            } catch (Throwable) {
                Log::warning('analytics.subject_cleanup_unavailable');
            }
        });
    }
}
