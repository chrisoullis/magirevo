<?php

namespace App\Services;

use App\Models\EditorialArticle;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Models\RecipeTip;
use App\Support\AnalyticsVocabulary as Vocabulary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AnalyticsTracker
{
    public function consented(): bool
    {
        return request()->hasSession() && request()->session()->get('analytics_consent') === true;
    }

    public function humanRequest(): bool
    {
        return ! request()->isMethod('HEAD')
            && ! preg_match('/bot|crawler|spider|preview|facebookexternalhit|headless|slurp/i', (string) request()->userAgent())
            && ! in_array(strtolower((string) request()->header('Purpose')), ['prefetch', 'preview'], true)
            && ! str_contains(strtolower((string) request()->header('Sec-Purpose')), 'prefetch');
    }

    public function enabled(string $code): bool
    {
        return config('analytics.enabled') && Vocabulary::valid($code)
            && config(in_array($code, Vocabulary::SHARES, true) ? 'analytics.share_enabled' : 'analytics.product_enabled');
    }

    /** Resolve visibility again; caller models and browser revision IDs are not authoritative. */
    public function recipe(string $code, Recipe $recipe, string $method = '', ?string $interaction = null): bool
    {
        if (! $this->enabled($code) || ! $this->consented() || ! $this->humanRequest()) {
            return false;
        }
        try {
            $current = Recipe::query()->find($recipe->getKey());
            if ($current === null || ! $current->isPubliclyAccessible()) {
                return false;
            }

            return $this->record($code, 'recipe', $current->id, $current->current_revision_id, $method, $interaction);
        } catch (Throwable) {
            return $this->unavailable();
        }
    }

    public function ingredient(Ingredient $ingredient): bool
    {
        if (! $this->enabled('ingredient_view') || ! $this->consented() || ! $this->humanRequest()) {
            return false;
        }
        try {
            if (! Ingredient::query()->publiclyVisible(app()->getLocale())->whereKey($ingredient->id)->exists()) {
                return false;
            }

            return $this->record('ingredient_view', 'ingredient', $ingredient->id);
        } catch (Throwable) {
            return $this->unavailable();
        }
    }

    public function editorial(string $code, EditorialArticle|RecipeTip $content): bool
    {
        if (! in_array($code, Vocabulary::EDITORIAL, true) || ! $this->enabled($code) || ! $this->consented() || ! $this->humanRequest()) {
            return false;
        }

        try {
            $isArticle = $content instanceof EditorialArticle;
            if ($isArticle === ($code === 'recipe_tip_expand')) {
                return false;
            }
            $public = $content->newQuery()->published()->whereKey($content->id);
            if (! $isArticle) {
                $public->withCurrentPublicRecipe();
            }

            return $public->exists() && $this->record($code, $isArticle ? 'article' : 'tip', $content->id);
        } catch (Throwable) {
            return $this->unavailable();
        }
    }

    /** Optional private workflows emit anonymous global totals only, with no locale dimension. */
    public function feature(string $code, ?string $interaction = null): bool
    {
        if (! $this->enabled($code) || ! $this->consented() || ! $this->humanRequest()) {
            return false;
        }

        return $this->record($code, 'feature', 0, null, '', $interaction);
    }

    /** Approved global operational counters; never copy operational audit context here. */
    public function operational(string $code, string $method, ?string $interaction = null): bool
    {
        if (! in_array($code, Vocabulary::OPERATIONAL, true) || ! $this->enabled($code)) {
            return false;
        }

        return $this->record($code, 'feature', 0, null, $method, $interaction, true);
    }

    private function record(string $code, string $subject = 'feature', int $id = 0, ?int $revision = null, string $method = '', ?string $interaction = null, bool $operational = false): bool
    {
        if (! Vocabulary::valid($code) || ! in_array($method, Vocabulary::METHODS, true)
            || ($interaction !== null && ! Str::isUuid($interaction))
            || (! $operational && in_array($code, Vocabulary::OPERATIONAL, true))) {
            return false;
        }
        $nonce = $interaction ?? (string) Str::uuid();
        $dedup = hash('sha256', implode('|', [$code, $subject, $id, $method, $nonce]));
        $now = now('UTC');
        $dimensions = ['metric_code' => $code, 'subject_type' => $subject, 'subject_id' => $id,
            'method' => $method, 'locale' => $subject === 'feature' ? '' : (app()->getLocale() === 'el' ? 'el' : 'en')];
        // Deferring avoids holding analytics locks while domain services still acquire recipe/plan locks.
        // Laravel discards the callback on rollback; no metrics for unsuccessful domain operations.
        $write = function () use ($operational, $dedup, $dimensions, $revision, $now): bool {
            try {
                return DB::transaction(function () use ($operational, $dedup, $dimensions, $revision, $now): bool {
                    DB::select('SELECT pg_advisory_xact_lock(184021911)');
                    $inserted = $operational
                        ? DB::table('analytics_receipts')->insertOrIgnore(['dedup_key' => $dedup, 'created_at' => $now])
                        : DB::table('analytics_events')->insertOrIgnore(['dedup_key' => $dedup, ...$dimensions, 'recipe_revision_id' => $revision, 'occurred_at' => $now]);
                    if ($inserted === 0) {
                        return false;
                    }
                    $key = ['metric_date' => $now->toDateString(), ...$dimensions];
                    DB::table('analytics_daily_metrics')->insertOrIgnore([...$key, 'event_count' => 0]);
                    DB::table('analytics_daily_metrics')->where($key)->increment('event_count');

                    return true;
                }, 3);
            } catch (Throwable) {
                return $this->unavailable();
            }
        };
        if (DB::transactionLevel() > 0) {
            return DB::afterCommit($write) ?? true;
        }

        return $write();
    }

    private function unavailable(): bool
    {
        Log::warning('analytics.write_unavailable');

        return false;
    }
}
