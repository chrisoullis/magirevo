<?php

namespace Tests\Feature;

use App\Enums\HouseholdRole;
use App\Enums\MealType;
use App\Enums\RecipeVisibility;
use App\Models\Household;
use App\Models\Ingredient;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\Unit;
use App\Models\User;
use App\Services\MealPlanService;
use App\Services\PlanIngredientCollector;
use App\Services\RecipeComponentResolver;
use App\Services\RecipeMediaMetadata;
use App\Services\RecipePublishingService;
use App\Services\RecipeShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RecipeReadBatchTest extends TestCase
{
    use RefreshDatabase;

    private function published(): Recipe
    {
        $recipe = Recipe::factory()->complete()->create();
        app(RecipePublishingService::class)->publish($recipe);

        return $recipe->fresh();
    }

    public function test_cover_batches_recheck_visibility_and_deletion_with_the_same_loaded_models(): void
    {
        $recipe = $this->published();
        $held = collect([$recipe->load('media.translations')]);
        $metadata = app(RecipeMediaMetadata::class);
        $placeholder = asset('images/recipe-placeholder.svg');
        $this->assertNotSame($placeholder, $metadata->coverUrlsFor($held)[$recipe->id]);

        DB::table('recipes')->where('id', $recipe->id)->update(['visibility' => 'private']);
        $this->assertSame(RecipeVisibility::Public, $recipe->visibility, 'The caller deliberately holds a stale model.');
        $this->assertSame($placeholder, $metadata->coverUrlsFor($held)[$recipe->id]);

        DB::table('recipes')->where('id', $recipe->id)->update(['visibility' => 'public', 'deleted_at' => now()]);
        $this->assertSame($placeholder, $metadata->coverUrlsFor($held)[$recipe->id]);
    }

    public function test_cover_batches_recheck_nested_source_access_after_an_earlier_success(): void
    {
        $source = $this->published();
        $parent = Recipe::factory()->complete()->create();
        RecipeIngredient::factory()->for($parent)->component($source->currentRevision)->create();
        app(RecipePublishingService::class)->publish($parent);
        $held = collect([$parent->fresh()->load('media.translations')]);
        $metadata = app(RecipeMediaMetadata::class);
        $placeholder = asset('images/recipe-placeholder.svg');
        $this->assertNotSame($placeholder, $metadata->coverUrlsFor($held)[$parent->id]);

        DB::table('recipes')->where('id', $source->id)->update(['visibility' => 'private']);
        $this->assertSame($placeholder, $metadata->coverUrlsFor($held)[$parent->id]);
    }

    public function test_flat_public_cover_query_count_is_bounded_as_the_collection_grows(): void
    {
        $recipes = collect();
        foreach (range(1, 12) as $index) {
            $recipes->push($this->published()->load('media.translations'));
        }
        $count = function ($items): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $urls = app(RecipeMediaMetadata::class)->coverUrlsFor($items);
                $this->assertCount($items->count(), $urls);

                return count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
            }
        };
        $small = $count($recipes->take(2));
        $large = $count($recipes);
        $this->assertGreaterThan(0, $small);
        $this->assertSame($small, $large);
    }

    public function test_collector_rechecks_live_flat_quantities_and_units_on_each_operation(): void
    {
        $owner = User::factory()->create();
        $recipe = Recipe::factory()->published()->create(['base_servings' => 2]);
        $unit = Unit::factory()->create();
        $line = RecipeIngredient::factory()->for($recipe)->create(['ingredient_id' => Ingredient::factory(), 'quantity' => '100', 'unit_id' => $unit->id]);
        $plan = MealPlan::factory()->create(['created_by' => $owner->id]);
        MealPlanEntry::factory()->create(['meal_plan_id' => $plan->id, 'recipe_id' => $recipe->id, 'planned_recipe_revision_id' => null, 'servings' => 2]);
        $collector = app(PlanIngredientCollector::class);
        $this->assertSame(100.0, (float) $collector->collect($plan)['lines'][0]->quantity);
        $line->update(['quantity' => '250']);
        $unit->update(['code' => 'new-read-unit']);
        $next = $collector->collect($plan);
        $this->assertSame(250.0, (float) $next['lines'][0]->quantity);
        $this->assertSame('new-read-unit', $next['lines'][0]->unit->code);
    }

    public function test_collector_rechecks_recipient_grants_for_every_household_read(): void
    {
        Notification::fake();
        $owner = User::factory()->contributor()->create();
        $recipient = User::factory()->create();
        $recipe = Recipe::factory()->create(['author_id' => $owner->id, 'visibility' => 'shared', 'base_servings' => 2]);
        RecipeIngredient::factory()->for($recipe)->create(['quantity' => '100']);
        $share = app(RecipeShareService::class)->share($owner, $recipe, $recipient->email, 'en');
        $household = Household::factory()->ownedBy($owner)->withMember($recipient, HouseholdRole::Member)->create();
        $plan = MealPlan::factory()->create(['household_id' => $household->id, 'created_by' => $owner->id]);
        $entry = app(MealPlanService::class)->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 2);
        $collector = app(PlanIngredientCollector::class);
        $this->assertCount(1, $collector->collect($plan)['lines']);

        app(RecipeShareService::class)->revoke($owner, $share);
        $next = $collector->collect($plan);
        $this->assertSame([], $next['lines']);
        $this->assertSame([$entry->id], $next['excluded_entry_ids']);
    }

    public function test_a_reader_retained_by_a_callback_does_not_keep_completed_batch_inputs(): void
    {
        $owner = User::factory()->create();
        $recipe = Recipe::factory()->published()->create(['base_servings' => 2]);
        $line = RecipeIngredient::factory()->for($recipe)->create(['quantity' => '100', 'unit_id' => null]);
        $reader = app(RecipeComponentResolver::class)->withReadBatch([$recipe], function ($reader, $subjects) use ($owner) {
            $this->assertSame(100.0, (float) $reader->resolve($subjects[0], $owner, '2')['lines'][0]->quantity);

            return $reader;
        });
        $line->update(['quantity' => '250']);
        $this->assertSame(250.0, (float) $reader->resolve($recipe->fresh(), $owner, '2')['lines'][0]->quantity);
    }
}
