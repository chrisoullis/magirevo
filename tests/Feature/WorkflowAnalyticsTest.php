<?php

namespace Tests\Feature;

use App\Enums\MealType;
use App\Livewire\WhatCanICook;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\User;
use App\Services\AnalyticsActionToken;
use App\Services\BatchCookService;
use App\Services\CookingSessionService;
use App\Services\MealPlanService;
use App\Services\MealPlanTemplateService;
use App\Services\ShoppingListService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class WorkflowAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['analytics.enabled' => true, 'analytics.product_enabled' => true, 'cooking.sessions_enabled' => true]);
        Event::listen(RouteMatched::class, function ($event): void {
            if (! $event->request->hasSession()) {
                $event->request->setLaravelSession(app('session')->driver());
            }
        });
        $this->withSession(['analytics_consent' => true])->get('/en/analytics-preferences');
    }

    public function test_planner_shopping_and_template_outcomes_have_no_private_dimensions(): void
    {
        $owner = User::factory()->contributor()->create();
        $plans = app(MealPlanService::class);
        $plan = $plans->ensurePlan($owner, null, now());
        $this->assertSame($plan->id, $plans->ensurePlan($owner, null, now())->id);
        $recipe = Recipe::factory()->published()->create();
        $plans->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 2, 'Private schedule');
        $lists = app(ShoppingListService::class);
        $list = $lists->ensureList($owner, $plan);
        $lists->generate($owner, $list);
        $lists->generate($owner, $list);
        $templates = app(MealPlanTemplateService::class);
        $template = $templates->saveFromPlan($owner, $plan, 'Private template')['template'];
        $other = $plans->ensurePlan($owner, null, now()->addWeek());
        $templates->apply($owner, $template, $other);
        $templates->apply($owner, $template, $other);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'plan_recipe_added', 'event_count' => 2]);
        $batches = app(BatchCookService::class);
        $batch = $batches->create($owner, null, $recipe, 4, $plan->week_start);
        $batches->scheduleLeftover($owner, $batch, $plan->week_start->addDay(), MealType::Dinner, 2);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'plan_recipe_added', 'event_count' => 3]);
        foreach (['shopping_generated', 'shopping_regenerated', 'plan_reused'] as $code) {
            $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => $code, 'event_count' => 1, 'subject_type' => 'feature', 'subject_id' => 0, 'locale' => '']);
        }
        $this->assertSame(0, DB::table('analytics_events')->where('subject_id', '<>', 0)->count());
        $this->assertStringNotContainsString('Private', json_encode(DB::table('analytics_events')->get()));
    }

    public function test_cooking_authoritative_start_progress_timer_completion_and_exit(): void
    {
        $owner = User::factory()->contributor()->create();
        $recipe = Recipe::factory()->complete()->create(['author_id' => $owner->id]);
        $recipe->steps()->first()->update(['duration_minutes' => 1]);
        $this->actingAs($owner);
        $service = app(CookingSessionService::class);
        $key = (string) Str::uuid();
        $session = $service->start($owner, $recipe->id, $key);
        $service->start($owner, $recipe->id, $key);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'cooking_started', 'event_count' => 1]);
        $this->postJson('/en/analytics/cooking', ['session' => $session->id, 'interaction' => (string) Str::uuid(), 'action' => 'abandoned'])->assertNoContent();
        $session = $service->update($owner, $session->id, $session->version, ['action' => 'timer_start', 'step' => 's0']);
        $session = $service->update($owner, $session->id, $session->version, ['action' => 'step_status', 'step' => 's0', 'status' => 'completed']);
        $service->update($owner, $session->id, $session->version, ['action' => 'step_status', 'step' => 's0', 'status' => 'completed']);
        foreach (['cooking_progress', 'cooking_completed', 'cooking_timer_used', 'cooking_abandoned'] as $code) {
            $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => $code, 'event_count' => 1, 'subject_id' => 0]);
        }
        $this->postJson('/en/analytics/cooking', ['session' => $session->id, 'interaction' => (string) Str::uuid(), 'action' => 'abandoned'])->assertNoContent();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'cooking_abandoned', 'event_count' => 1]);
        $this->post('/en/analytics-preferences', ['consent' => 'refuse']);
        $service->start($owner, $recipe->id, (string) Str::uuid());
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'cooking_started', 'event_count' => 1]);
    }

    public function test_guest_cooking_is_public_only_idempotent_and_consent_gated(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $payload = ['token' => app(AnalyticsActionToken::class)->issue($recipe), 'action' => 'started', 'interaction' => (string) Str::uuid()];
        $this->postJson('/en/analytics/cooking', $payload)->assertNoContent();
        $this->postJson('/en/analytics/cooking', $payload)->assertNoContent();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'cooking_started', 'event_count' => 1, 'subject_id' => 0]);
        $recipe->forceFill(['visibility' => 'private'])->save();
        $this->postJson('/en/analytics/cooking', $payload)->assertNotFound();
    }

    public function test_what_can_i_cook_measures_explicit_submissions_without_pantry_contents(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $ingredient = Ingredient::factory()->create(['en' => ['name' => 'Onion'], 'el' => ['name' => 'Κρεμμύδι']]);
        RecipeIngredient::factory()->create(['recipe_id' => $recipe->id, 'ingredient_id' => $ingredient->id]);
        $component = Livewire::test(WhatCanICook::class, ['locale' => 'en'])->call('selectIngredient', $ingredient->id)->assertOk();
        $this->assertDatabaseMissing('analytics_events', ['metric_code' => 'cook_query']);
        $component->call('findRecipes')->assertOk()->set('maximumMinutes', '1')->call('findRecipes')->assertOk();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'cook_query', 'event_count' => 2, 'subject_id' => 0]);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'cook_zero_results', 'event_count' => 1]);
        $this->assertStringNotContainsString('Onion', json_encode(DB::table('analytics_events')->get()));
    }
}
