<?php

namespace Tests\Feature;

use App\Livewire\IngredientIndex;
use App\Models\Ingredient;
use App\Models\IngredientCatalogGroup;
use App\Models\Recipe;
use App\Models\User;
use App\Services\AnalyticsReportService;
use App\Services\AnalyticsTracker;
use App\Services\Recipes\RecipeForkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\CreatesVariationSource;
use Tests\TestCase;

class ExtendedAnalyticsTest extends TestCase
{
    use CreatesVariationSource;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['analytics.enabled' => true, 'analytics.product_enabled' => true, 'recipe-variations.enabled' => true]);
        Event::listen(RouteMatched::class, function ($event): void {
            if (! $event->request->hasSession()) {
                $event->request->setLaravelSession(app('session')->driver());
            }
        });
        $this->withSession(['analytics_consent' => true])->get('/en/analytics-preferences');
    }

    public function test_encyclopedia_views_search_zero_results_and_revocation_are_privacy_filtered(): void
    {
        $ingredient = Ingredient::factory()->create(['catalog_group_id' => IngredientCatalogGroup::factory()->create(['en' => ['name' => 'Herbs'], 'el' => ['name' => 'Μυρωδικά']])->id,
            'en' => ['name' => 'Mint', 'slug' => 'analytics-mint'], 'el' => ['name' => 'Μέντα', 'slug' => 'analytics-menta']]);
        $this->get('/en/ingredients/analytics-mint')->assertOk();
        $this->assertDatabaseHas('analytics_events', ['metric_code' => 'ingredient_view', 'subject_id' => $ingredient->id]);
        $component = Livewire::test(IngredientIndex::class, ['locale' => 'en'])->set('search', 'private@example.test')->assertOk();
        $this->assertDatabaseMissing('analytics_events', ['metric_code' => 'ingredient_search']);
        $component->call('searchIngredients')->assertOk();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'ingredient_search_zero_results', 'event_count' => 1]);
        $ingredient->update(['is_active' => false]);
        $this->get('/en/ingredients/analytics-mint')->assertNotFound();
        $report = app(AnalyticsReportService::class)->report(User::factory()->admin()->create(), now()->toDateString(), now()->toDateString());
        $this->assertSame([], $report['ingredients']);
        $this->assertStringNotContainsString('private@example.test', json_encode(DB::table('analytics_events')->get()));
    }

    public function test_full_encyclopedia_search_get_records_zero_results_without_terms(): void
    {
        $this->get('/en/ingredients?search=unfindable-encyclopedia-search')->assertOk();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'ingredient_search', 'event_count' => 1]);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'ingredient_search_zero_results', 'event_count' => 1]);
    }

    public function test_variation_creation_counts_public_source_only_once_for_idempotent_fork(): void
    {
        $source = $this->source();
        $actor = User::factory()->create();
        $key = (string) Str::uuid();
        $service = app(RecipeForkService::class);
        $variation = $service->fork($actor, $source, ['idempotency_key' => $key]);
        $service->fork($actor, $source, ['idempotency_key' => $key]);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'variation_created', 'subject_id' => $source->id, 'event_count' => 1]);
        $this->assertDatabaseMissing('analytics_events', ['subject_id' => $variation->id]);
    }

    public function test_contributor_report_contains_only_public_bylines_and_current_public_recipes(): void
    {
        $publicAuthor = User::factory()->contributor()->create(['name' => 'Public byline']);
        $privateAuthor = User::factory()->contributor()->create(['name' => 'Private person']);
        $recipe = Recipe::factory()->published()->create(['author_id' => $publicAuthor->id]);
        Recipe::factory()->create(['author_id' => $privateAuthor->id]);
        app(AnalyticsTracker::class)->recipe('recipe_view', $recipe);
        $report = app(AnalyticsReportService::class)->report(User::factory()->admin()->create(), now()->toDateString(), now()->toDateString());
        $this->assertSame('Public byline', $report['contributors'][0]['name']);
        $this->assertSame(1, $report['contributors'][0]['published']);
        $this->assertStringNotContainsString('Private person', json_encode($report));
        $recipe->delete();
        $report = app(AnalyticsReportService::class)->report(User::factory()->admin()->create(), now()->toDateString(), now()->toDateString());
        $this->assertSame([], $report['contributors']);
        $this->assertSame([], $report['view_top']);
    }
}
