<?php

namespace App\Http\Controllers;

use App\Models\EditorialArticle;
use App\Models\Recipe;
use App\Services\AnalyticsTracker;
use Illuminate\Http\Response;

class EditorialAnalyticsController
{
    public function article(string $locale, int $article, string $kind, int $item, AnalyticsTracker $analytics): Response
    {
        $code = $kind === 'recipe' ? 'article_recipe_click' : 'article_related_tip_click';
        if (! $analytics->enabled($code) || ! $analytics->consented()) {
            return response()->noContent();
        }
        $content = EditorialArticle::published()->whereHas('translations', fn ($query) => $query->where('locale', $locale))->findOrFail($article);
        $relation = $kind === 'recipe' ? $content->recipes()->published() : $content->tips()->published()->withCurrentPublicRecipe();
        abort_unless($relation->whereKey($item)->exists(), 404);
        $analytics->editorial($code, $content);

        return response()->noContent();
    }

    public function tip(string $locale, int $recipe, int $tip, AnalyticsTracker $analytics): Response
    {
        if (! $analytics->enabled('recipe_tip_expand') || ! $analytics->consented()) {
            return response()->noContent();
        }
        $recipe = Recipe::published()->findOrFail($recipe);
        $content = $recipe->editorialTips()->published()->wherePivot('recipe_revision_id', $recipe->current_revision_id)
            ->whereHas('translations', fn ($query) => $query->where('locale', $locale))->findOrFail($tip);
        $analytics->editorial('recipe_tip_expand', $content);

        return response()->noContent();
    }
}
