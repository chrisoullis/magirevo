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
use App\Support\BaselineMigrator;
use App\Support\TestDatabaseGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend('migrator', static fn ($migrator, $app) => new BaselineMigrator(
            $migrator->getRepository(), $app['db'], $app['files'], $app['events'],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('testing') || defined('PHPUNIT_COMPOSER_INSTALL')) {
            Event::listen(ConnectionEstablished::class, TestDatabaseGuard::class);
        }

        $throttled = fn (Request $request, array $headers) => response(
            __('passwords.throttled', [], $request->route('locale')), 429, [...$headers, 'Cache-Control' => 'no-store'],
        );

        RateLimiter::for('password-link', function (Request $request) use ($throttled): array {
            $email = $request->input('email');
            $emailKey = is_string($email) ? strtolower(trim(substr($email, 0, 255))) : '';

            return [
                Limit::perMinute(10)->by('ip:'.$request->ip())->response($throttled),
                Limit::perMinutes(15, 3)->by('email:'.hash_hmac('sha256', $emailKey, config('app.key')))->response($throttled),
            ];
        });

        RateLimiter::for('newsletter-delivery', fn () => Limit::perSecond(max(1, (int) config('newsletter.sends_per_second'))));

        RateLimiter::for('newsletter-subscribe', function (Request $request): array {
            $email = $request->input('email');
            $normalized = is_string($email) ? strtolower(trim(substr($email, 0, 255))) : '';

            return [
                Limit::perMinute(10)->by('ip:'.$request->ip()),
                Limit::perHour(3)->by('email:'.hash_hmac('sha256', $normalized, config('app.key'))),
            ];
        });

        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(10)
            ->by($request->ip())->response($throttled));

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
