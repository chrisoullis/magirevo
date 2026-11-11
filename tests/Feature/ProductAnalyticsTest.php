<?php

namespace Tests\Feature;

use App\Livewire\RecipeIndex;
use App\Models\Recipe;
use App\Models\User;
use App\Services\AnalyticsReportService;
use App\Services\AnalyticsTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class ProductAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(RouteMatched::class, function ($event): void {
            if (! $event->request->hasSession()) {
                $event->request->setLaravelSession(app('session')->driver());
            }
        });
        config(['analytics.enabled' => true, 'analytics.product_enabled' => true, 'analytics.share_enabled' => true]);
    }

    public function test_recipe_views_and_save_transitions_observe_consent_and_visibility(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $url = '/en/recipes/'.$recipe->translate('en')->slug;
        $this->get($url)->assertOk();
        $this->assertDatabaseCount('analytics_events', 0);
        $this->withSession(['analytics_consent' => true])->get($url)->assertOk();
        $this->assertDatabaseHas('analytics_events', ['metric_code' => 'recipe_view', 'subject_id' => $recipe->id]);
        $user = User::factory()->create();
        $this->actingAs($user)->post('/en/recipes/'.$recipe->id.'/save')->assertRedirect();
        $this->actingAs($user)->post('/en/recipes/'.$recipe->id.'/save')->assertRedirect();
        foreach (['favorite_added', 'favorite_removed'] as $code) {
            $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => $code, 'event_count' => 1]);
        }
        $this->post('/en/analytics-preferences', ['consent' => 'refuse']);
        $this->get($url)->assertOk();
        $this->assertSame(1, DB::table('analytics_events')->where('metric_code', 'recipe_view')->count());
    }

    public function test_search_submission_records_zero_results_without_terms_or_keystrokes(): void
    {
        $this->withSession(['analytics_consent' => true])->get('/en/analytics-preferences');
        Livewire::test(RecipeIndex::class, ['locale' => 'en'])->set('search', 'private@example.test')->assertOk()->call('searchRecipes')->assertOk()->call('loadMore')->assertOk();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'search_performed', 'event_count' => 1, 'subject_id' => 0]);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'search_zero_results', 'event_count' => 1]);
        $this->assertStringNotContainsString('private@example.test', json_encode(DB::table('analytics_events')->get()));
    }

    public function test_full_search_get_records_an_actual_zero_result_submission(): void
    {
        $this->withSession(['analytics_consent' => true])->get('/en?q=unfindable-analytics-search')->assertOk();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'search_performed', 'event_count' => 1]);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'search_zero_results', 'event_count' => 1]);
    }

    public function test_public_counter_is_default_off_and_excludes_private_operational_shares(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $this->withSession(['analytics_consent' => true])->get('/en/analytics-preferences');
        $tracker = app(AnalyticsTracker::class);
        for ($i = 0; $i < 20; $i++) {
            $tracker->recipe('recipe_share_copy_success', $recipe, 'copy_link');
            $tracker->operational('recipe_share_internal_created', 'internal');
        }
        $reports = app(AnalyticsReportService::class);
        $this->assertNull($reports->publicShareCount($recipe));
        config(['analytics.public_share_count_enabled' => true]);
        $this->assertSame(20, $reports->publicShareCount($recipe));
        $recipe->forceFill(['visibility' => 'private'])->save();
        $this->assertNull($reports->publicShareCount($recipe));
    }
}
