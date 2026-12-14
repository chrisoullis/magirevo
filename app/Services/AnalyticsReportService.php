<?php

namespace App\Services;

use App\Models\EditorialArticle;
use App\Models\Ingredient;
use App\Models\NewsletterDelivery;
use App\Models\Recipe;
use App\Models\RecipeTip;
use App\Models\User;
use App\Support\AnalyticsVocabulary as Vocabulary;
use App\Support\AppPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AnalyticsReportService
{
    public function authorize(?User $user, bool $export = false): void
    {
        abort_unless($user?->isAdministrator() && $user->can($export ? AppPermissions::ANALYTICS_EXPORT : AppPermissions::ANALYTICS_VIEW), 403);
    }

    public function dates(string $from, string $to): array
    {
        Validator::make(['from' => $from, 'to' => $to], ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']])->validate();
        $start = CarbonImmutable::parse($from, 'UTC');
        $end = CarbonImmutable::parse($to, 'UTC');
        if ($start->diffInDays($end) > 365 || $end->isAfter(now('UTC')->endOfDay())) {
            throw ValidationException::withMessages(['to' => __('analytics.invalid_dates')]);
        }

        return [$start, $end];
    }

    public function query(string $from, string $to): Builder
    {
        $this->dates($from, $to);

        return DB::table('analytics_daily_metrics')->whereIn('metric_code', [...Vocabulary::SHARES, ...Vocabulary::PRODUCT])->whereIn('method', Vocabulary::METHODS)->whereBetween('metric_date', [$from, $to])
            ->where(function (Builder $query): void {
                $query->where('subject_type', 'feature')->orWhere(function (Builder $recipes): void {
                    $recipes->where('subject_type', 'recipe')->whereIn('subject_id', Recipe::query()->published()->select('recipes.id'));
                })->orWhere(function (Builder $ingredients): void {
                    $ingredients->where('subject_type', 'ingredient')->whereIn('subject_id', Ingredient::query()->publiclyVisible(app()->getLocale())->select('ingredients.id'));
                })->orWhere(function (Builder $articles): void {
                    $articles->where('subject_type', 'article')->whereIn('subject_id', EditorialArticle::published()->select('id'));
                })->orWhere(function (Builder $tips): void {
                    $tips->where('subject_type', 'tip')->whereIn('subject_id', RecipeTip::published()->withCurrentPublicRecipe()->select('id'));
                });
            });
    }

    /** Suppress each anonymous daily bucket before any rollup, preventing differencing via date filters. */
    public function rows(User $user, string $from, string $to): Collection
    {
        $this->authorize($user);

        $rows = $this->query($from, $to)->orderBy('metric_date')->orderBy('metric_code')->limit(50001)->get();
        if ($rows->count() > 50000) {
            throw ValidationException::withMessages(['from' => __('analytics.too_many_rows')]);
        }

        return $rows->map(function ($row): array {
            return ['date' => $row->metric_date, 'code' => $row->metric_code, 'subject' => $row->subject_type,
                'id' => (int) $row->subject_id, 'method' => $row->method, 'locale' => $row->locale,
                'count' => $row->subject_type === 'feature' && $row->event_count < max(20, (int) config('analytics.suppression_threshold')) ? null : (int) $row->event_count];
        });
    }

    public function report(User $user, string $from, string $to): array
    {
        $rows = $this->rows($user, $from, $to);
        $sum = fn (Collection $items): ?int => $items->contains(fn ($row) => $row['count'] === null) ? null : (int) $items->sum('count');
        $totals = [];
        foreach ([...Vocabulary::SHARES, ...Vocabulary::PRODUCT] as $code) {
            $totals[$code] = $sum($rows->where('code', $code));
        }
        $actions = $rows->whereIn('code', Vocabulary::ACTIONS);
        $trend = [];
        [$start, $end] = $this->dates($from, $to);
        $actionsByDate = $actions->groupBy('date');
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $trend[$day->toDateString()] = $sum($actionsByDate->get($day->toDateString(), collect()));
        }
        $methods = $actions->groupBy('method')->map($sum)->all();
        $recipeGroups = $rows->where('subject', 'recipe')->groupBy('id');
        $ranked = $recipeGroups->map(fn ($items, $id) => ['id' => (int) $id,
            'shares' => $sum($items->whereIn('code', Vocabulary::ACTIONS)), 'views' => $sum($items->where('code', 'recipe_view'))]);
        $shareRanking = $ranked->sortByDesc('shares')->take(20);
        $viewRanking = $ranked->sortByDesc('views')->take(20);
        $recipes = Recipe::query()->published()->whereIn('id', $shareRanking->pluck('id')->merge($viewRanking->pluck('id'))->unique())
            ->with('translations')->withCount('favoritedBy')->get()->keyBy('id');
        $present = function ($row) use ($recipes): array {
            $recipe = $recipes->get($row['id']);
            $translation = $recipe?->displayTranslation(app()->getLocale());

            return [...$row, 'title' => $translation?->title,
                'url' => $translation ? route('recipes.show', ['locale' => $translation->locale, 'slug' => $translation->slug]) : null,
                'saves' => (int) ($recipe?->favorited_by_count ?? 0)];
        };
        $top = $shareRanking->map($present)->filter(fn ($row) => $row['url'] !== null)->values()->all();
        $viewTop = $viewRanking->map($present)->filter(fn ($row) => $row['url'] !== null && $row['views'] > 0)->values()->all();
        $weekly = $rows->filter(fn ($row) => str_starts_with($row['code'], 'weekly_plan_'))->values()->all();
        $ingredientRanking = $rows->where('subject', 'ingredient')->groupBy('id')
            ->map(fn ($items, $id) => ['id' => (int) $id, 'count' => $sum($items)])->sortByDesc('count')->take(20);
        $ingredients = Ingredient::query()->publiclyVisible(app()->getLocale())->whereIn('id', $ingredientRanking->pluck('id'))->with('translations')->get()->keyBy('id');
        $ingredientTop = $ingredientRanking->map(fn ($row) => [...$row, 'name' => $ingredients->get($row['id'])?->getTranslation(app()->getLocale(), false)?->name])
            ->filter(fn ($row) => $row['name'] !== null)->values()->all();
        $authorCounts = Recipe::query()->published()->select('author_id')->selectRaw('count(*) as published_count')->groupBy('author_id')->orderByDesc('published_count')->limit(20)->get();
        $publicAuthors = User::query()->whereIn('id', $authorCounts->pluck('author_id'))->get(['id', 'name'])->keyBy('id');
        $recipeAuthors = Recipe::query()->published()->whereIn('id', $recipeGroups->keys())->pluck('author_id', 'id');
        $activityByAuthor = $rows->where('subject', 'recipe')->groupBy(fn ($row) => $recipeAuthors->get($row['id'], 0));
        $contributors = $authorCounts->map(function ($author) use ($publicAuthors, $activityByAuthor, $sum) {
            $activity = $activityByAuthor->get($author->author_id, collect());

            return ['name' => $publicAuthors->get($author->author_id)?->name ?? '', 'published' => (int) $author->published_count,
                'views' => $sum($activity->where('code', 'recipe_view')), 'shares' => $sum($activity->whereIn('code', Vocabulary::ACTIONS))];
        })->values()->all();
        $searches = $totals['search_performed'];
        $zeroes = $totals['search_zero_results'];
        $zeroRate = $searches !== null && $zeroes !== null && $searches >= 20 && $zeroes <= $searches ? round(100 * $zeroes / $searches, 1) : null;
        $cookQueries = $totals['cook_query'];
        $cookZeroes = $totals['cook_zero_results'];
        $cookZeroRate = $cookQueries !== null && $cookZeroes !== null && $cookQueries >= 20 && $cookZeroes <= $cookQueries ? round(100 * $cookZeroes / $cookQueries, 1) : null;

        $editorial = $this->editorialBreakdown($rows);
        $campaigns = config('analytics.enabled') && config('analytics.product_enabled')
            ? NewsletterDelivery::query()->join('newsletter_campaigns', 'newsletter_campaigns.id', '=', 'newsletter_deliveries.newsletter_campaign_id')
                ->where('newsletter_deliveries.created_at', '>=', $start)
                ->where('newsletter_deliveries.created_at', '<', $end->addDay())
                ->groupBy('newsletter_campaigns.id', 'newsletter_campaigns.name', 'newsletter_deliveries.locale', 'newsletter_deliveries.status')
                ->selectRaw('newsletter_campaigns.name, newsletter_deliveries.locale, newsletter_deliveries.status, COUNT(*) AS count')
                ->orderByDesc('newsletter_campaigns.id')->limit(100)->get()->all()
            : [];

        return ['editorial' => $editorial, 'campaigns' => $campaigns, 'view_top' => $viewTop, 'ingredients' => $ingredientTop, 'contributors' => $contributors,
            'search_zero_rate' => $zeroRate, 'cook_zero_rate' => $cookZeroRate, 'totals' => $totals, 'share_actions' => $sum($actions), 'trend' => $trend, 'methods' => $methods, 'top' => $top, 'weekly' => $weekly, 'rows' => $rows->all()];
    }

    private function editorialBreakdown(Collection $rows): array
    {
        $groups = $rows->whereIn('subject', ['article', 'tip'])
            ->groupBy(fn (array $row): string => implode(':', [$row['subject'], $row['id'], $row['locale'], $row['code']]))
            ->map(function (Collection $items): array {
                return [...$items->first(), 'count' => (int) $items->sum('count')];
            })->sortByDesc('count')->take(100);

        $articles = EditorialArticle::published()->whereKey($groups->where('subject', 'article')->pluck('id')->unique()->all())
            ->with(['translations', 'category.translations'])->get()->keyBy('id');
        $tips = RecipeTip::published()->withCurrentPublicRecipe()->whereKey($groups->where('subject', 'tip')->pluck('id')->unique()->all())
            ->with(['translations', 'recipes' => fn ($recipes) => $recipes->published()
                ->whereRaw('recipe_tip_links.recipe_revision_id IS NOT DISTINCT FROM recipes.current_revision_id')->with('translations')])
            ->get()->keyBy('id');

        return $groups->map(function (array $row) use ($articles, $tips): array {
            $article = $articles->get($row['id']);
            $tip = $tips->get($row['id']);
            $copy = ($row['subject'] === 'article' ? $article : $tip)?->translate($row['locale'], false);
            $recipeSlug = $row['subject'] === 'tip' ? $tip?->recipes->first()?->translate($row['locale'], false)?->slug : null;

            return [...$row,
                'title' => $row['subject'] === 'article' ? $copy?->title : $copy?->heading,
                'topic' => $article?->category?->translate($row['locale'], false)?->name,
                'url' => $row['subject'] === 'article' && $copy?->slug
                    ? route('articles.show', ['locale' => $row['locale'], 'slug' => $copy->slug], false)
                    : ($recipeSlug ? route('recipes.show', ['locale' => $row['locale'], 'slug' => $recipeSlug], false).'#editorial-tips-title' : null),
            ];
        })->filter(fn (array $row): bool => filled($row['title']))->values()->all();
    }

    public function publicShareCount(Recipe $recipe): ?int
    {
        if (! config('analytics.public_share_count_enabled') || ! $recipe->isPubliclyAccessible()) {
            return null;
        }
        try {
            $count = (int) DB::table('analytics_daily_metrics')->where('subject_type', 'recipe')->where('subject_id', $recipe->id)->whereIn('metric_code', Vocabulary::ACTIONS)->sum('event_count');

            return $count >= max(20, (int) config('analytics.public_share_count_threshold')) ? $count : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
