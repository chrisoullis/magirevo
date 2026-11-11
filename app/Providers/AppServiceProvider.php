<?php

namespace App\Providers;

use App\Models\Ingredient;
use App\Models\IngredientAllergenAssessment;
use App\Models\IngredientComponent;
use App\Models\IngredientDietaryAssessment;
use App\Models\IngredientDietaryProfile;
use App\Models\IngredientSubstitution;
use App\Models\Media;
use App\Models\MediaTranslation;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\RecipeIngredientTranslation;
use App\Models\RecipeShare;
use App\Models\RecipeStep;
use App\Models\RecipeStepTranslation;
use App\Observers\AnalyticsSubjectObserver;
use App\Observers\DietaryRevalidationObserver;
use App\Observers\IngredientDietaryMetadataObserver;
use App\Observers\VariationMediaEditObserver;
use App\Services\AnalyticsNotificationListener;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(NotificationSent::class, [AnalyticsNotificationListener::class, 'handle']);
        Recipe::observe(AnalyticsSubjectObserver::class);
        Ingredient::observe(AnalyticsSubjectObserver::class);

        foreach ([Media::class, MediaTranslation::class] as $model) {
            $model::observe(VariationMediaEditObserver::class);
        }

        foreach ([Recipe::class, RecipeIngredient::class, RecipeStep::class, RecipeIngredientTranslation::class, RecipeStepTranslation::class, IngredientSubstitution::class, RecipeShare::class] as $model) {
            $model::observe(DietaryRevalidationObserver::class);
        }

        foreach ([IngredientComponent::class, IngredientDietaryProfile::class, IngredientDietaryAssessment::class, IngredientAllergenAssessment::class] as $model) {
            $model::observe(IngredientDietaryMetadataObserver::class);
        }

        if (app()->environment('local')) {
            Vite::createAssetPathsUsing(fn (string $path): string => '/'.ltrim($path, '/'));
        }
    }
}
