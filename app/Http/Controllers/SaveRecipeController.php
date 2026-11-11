<?php

namespace App\Http\Controllers;

use App\Models\Recipe;
use App\Services\AnalyticsTracker;
use Illuminate\Http\RedirectResponse;

class SaveRecipeController extends Controller
{
    public function __invoke(string $locale, Recipe $recipe): RedirectResponse
    {
        abort_unless(
            Recipe::query()->published()->whereKey($recipe->getKey())->exists(),
            404,
        );

        $changes = auth()->user()->favoriteRecipes()->toggle($recipe->id);
        $code = $changes['attached'] !== [] ? 'favorite_added' : 'favorite_removed';
        app(AnalyticsTracker::class)->recipe($code, $recipe);

        return back()->with('status', __('homepage.recipe_box_updated'));
    }
}
