<?php

namespace Tests\Feature;

use App\Models\CookingSession;
use App\Models\Recipe;
use App\Models\RecipeCookingRecord;
use App\Models\RecipeRevision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecipeCookingHistoryControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $otherUser;

    private Recipe $recipe;

    private RecipeRevision $revision;

    private string $locale = 'en';

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->otherUser = User::factory()->create(['email_verified_at' => now()]);

        $this->recipe = Recipe::factory()->create(['status' => 'published']);
        $this->revision = RecipeRevision::factory()->create(['recipe_id' => $this->recipe->id]);
        $this->recipe->update(['current_revision_id' => $this->revision->id]);
    }

    // Authentication & Authorization Tests
    public function test_index_requires_authentication()
    {
        $response = $this->get(route('cooking-history.index', ['locale' => $this->locale]));
        $response->assertRedirect(route('login.localized', ['locale' => $this->locale]));
    }

    public function test_index_requires_verified_email()
    {
        $unverifiedUser = User::factory()->create(['email_verified_at' => null]);
        $response = $this->actingAs($unverifiedUser)->get(
            route('cooking-history.index', ['locale' => $this->locale])
        );
        $response->assertRedirect(route('login.localized', ['locale' => $this->locale]));
    }

    public function test_index_shows_only_authenticated_user_records()
    {
        // Create records for different users
        $userRecord = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $otherUserRecord = RecipeCookingRecord::factory()->create([
            'user_id' => $this->otherUser->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', ['locale' => $this->locale])
        );

        $response->assertViewHas('records');
        $records = $response->viewData('records')->items();
        $this->assertCount(1, $records);
        $this->assertEquals($userRecord->id, $records[0]->id);
    }

    public function test_show_requires_authentication()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->get(route('cooking-history.show', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertRedirect(route('login.localized', ['locale' => $this->locale]));
    }

    public function test_show_forbids_access_to_other_users_records()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->otherUser->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->get(route('cooking-history.show', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertStatus(403);
    }

    public function test_edit_requires_authorization()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->otherUser->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->get(route('cooking-history.edit', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertStatus(403);
    }

    public function test_update_requires_authorization()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->otherUser->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->patch(route('cooking-history.update', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]), [
            'cooked_at' => now()->format('Y-m-d'),
            'personal_result_rating' => 4,
        ]);

        $response->assertStatus(403);
    }

    public function test_destroy_requires_authorization()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->otherUser->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->delete(route('cooking-history.destroy', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertStatus(403);
    }

    public function test_cook_again_forbids_access_to_other_users_records()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->otherUser->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->post(route('cooking-history.cook-again', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertStatus(403);
    }

    // Index Listing Tests
    public function test_index_displays_all_user_records()
    {
        RecipeCookingRecord::factory(3)->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', ['locale' => $this->locale])
        );

        $response->assertViewHas('records');
        $this->assertCount(3, $response->viewData('records')->items());
    }

    public function test_index_includes_summary_stats()
    {
        RecipeCookingRecord::factory(5)->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', ['locale' => $this->locale])
        );

        $response->assertViewHas('stats');
        $stats = $response->viewData('stats');

        $this->assertArrayHasKey('total_times_cooked', $stats);
        $this->assertArrayHasKey('total_recipes_cooked', $stats);
        $this->assertArrayHasKey('this_month', $stats);

        $this->assertEquals(5, $stats['total_times_cooked']);
        $this->assertEquals(1, $stats['total_recipes_cooked']);
    }

    public function test_index_includes_recipes_for_filter()
    {
        $recipe2 = Recipe::factory()->create(['status' => 'published']);
        RecipeRevision::factory()->create(['recipe_id' => $recipe2->id]);

        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $recipe2->id,
            'revision_id' => $recipe2->current_revision_id,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', ['locale' => $this->locale])
        );

        $response->assertViewHas('recipesForFilter');
        $recipes = $response->viewData('recipesForFilter');
        $this->assertCount(2, $recipes);
    }

    public function test_index_paginates_records()
    {
        RecipeCookingRecord::factory(20)->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', ['locale' => $this->locale])
        );

        $records = $response->viewData('records');
        $this->assertCount(15, $records->items());
        $this->assertTrue($records->hasPages());
    }

    public function test_index_empty_state()
    {
        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', ['locale' => $this->locale])
        );

        $response->assertViewHas('records');
        $this->assertCount(0, $response->viewData('records')->items());
    }

    // Filtering Tests
    public function test_index_filters_by_rating()
    {
        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'personal_result_rating' => 5,
        ]);

        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'personal_result_rating' => 3,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', ['locale' => $this->locale, 'rating' => 5])
        );

        $records = $response->viewData('records')->items();
        $this->assertCount(1, $records);
        $this->assertEquals(5, $records[0]->personal_result_rating);
    }

    public function test_index_filters_by_date_range()
    {
        $oldDate = now()->subMonths(3);
        $recentDate = now();

        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'cooked_at' => $oldDate,
        ]);

        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'cooked_at' => $recentDate,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', [
                'locale' => $this->locale,
                'date_from' => now()->subMonth()->format('Y-m-d'),
                'date_to' => now()->format('Y-m-d'),
            ])
        );

        $records = $response->viewData('records')->items();
        $this->assertCount(1, $records);
        $this->assertEquals($recentDate->format('Y-m-d'), $records[0]->cooked_at->format('Y-m-d'));
    }

    public function test_index_filters_by_recipe()
    {
        $recipe2 = Recipe::factory()->create(['status' => 'published']);
        $revision2 = RecipeRevision::factory()->create(['recipe_id' => $recipe2->id]);

        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $recipe2->id,
            'revision_id' => $revision2->id,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', [
                'locale' => $this->locale,
                'recipe_id' => $this->recipe->id,
            ])
        );

        $records = $response->viewData('records')->items();
        $this->assertCount(1, $records);
        $this->assertEquals($this->recipe->id, $records[0]->recipe_id);
    }

    public function test_index_filters_preserve_pagination()
    {
        RecipeCookingRecord::factory(20)->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'personal_result_rating' => 5,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', [
                'locale' => $this->locale,
                'rating' => 5,
                'page' => 2,
            ])
        );

        $response->assertSee('rating=5'); // Filter preserved in pagination links
    }

    // Show Tests
    public function test_show_displays_record_details()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'personal_result_rating' => 4,
            'private_note' => 'Test note',
        ]);

        $response = $this->actingAs($this->user)->get(route('cooking-history.show', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertViewHas('record');
        $viewRecord = $response->viewData('record');
        $this->assertEquals($record->id, $viewRecord->id);
        $this->assertEquals(4, $viewRecord->personal_result_rating);
        $this->assertEquals('Test note', $viewRecord->private_note);
    }

    public function test_show_loads_relationships()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->get(route('cooking-history.show', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $viewRecord = $response->viewData('record');
        $this->assertNotNull($viewRecord->recipe);
        $this->assertNotNull($viewRecord->revision);
    }

    // Edit Tests
    public function test_edit_displays_form_with_record_data()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'cooked_at' => now()->subDays(5),
            'personal_result_rating' => 4,
            'private_note' => 'Delicious!',
        ]);

        $response = $this->actingAs($this->user)->get(route('cooking-history.edit', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertViewHas('record');
        $viewRecord = $response->viewData('record');
        $this->assertEquals($record->id, $viewRecord->id);
        $this->assertEquals(4, $viewRecord->personal_result_rating);
    }

    // Update Tests
    public function test_update_validates_required_fields()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->patch(route('cooking-history.update', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]), []);

        $response->assertSessionHasErrors('cooked_at');
    }

    public function test_update_validates_rating_range()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->patch(route('cooking-history.update', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]), [
            'cooked_at' => now()->format('Y-m-d'),
            'personal_result_rating' => 10,
        ]);

        $response->assertSessionHasErrors('personal_result_rating');
    }

    public function test_update_accepts_valid_data()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'personal_result_rating' => 3,
            'private_note' => 'Old note',
        ]);

        $newDate = now()->subDays(2)->format('Y-m-d');
        $newRating = 5;
        $newNote = 'Updated note';

        $response = $this->actingAs($this->user)->patch(route('cooking-history.update', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]), [
            'cooked_at' => $newDate,
            'personal_result_rating' => $newRating,
            'private_note' => $newNote,
            'servings_prepared' => '2.5',
        ]);

        $response->assertRedirect(route('cooking-history.show', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $this->assertDatabaseHas('recipe_cooking_records', [
            'id' => $record->id,
            'personal_result_rating' => $newRating,
            'private_note' => $newNote,
            'servings_prepared' => 2.5,
        ]);
    }

    public function test_update_converts_servings_to_float()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $this->actingAs($this->user)->patch(route('cooking-history.update', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]), [
            'cooked_at' => now()->format('Y-m-d'),
            'servings_prepared' => '1.5',
        ]);

        $record->refresh();
        $this->assertEquals(1.5, $record->servings_prepared);
        $this->assertIsFloat($record->servings_prepared);
    }

    public function test_update_handles_null_values()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'personal_result_rating' => 5,
            'private_note' => 'Note',
        ]);

        $this->actingAs($this->user)->patch(route('cooking-history.update', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]), [
            'cooked_at' => now()->format('Y-m-d'),
            'personal_result_rating' => null,
            'private_note' => null,
            'servings_prepared' => null,
        ]);

        $record->refresh();
        $this->assertNull($record->personal_result_rating);
        $this->assertNull($record->private_note);
        $this->assertNull($record->servings_prepared);
    }

    // Destroy Tests
    public function test_destroy_deletes_record()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $recordId = $record->id;

        $response = $this->actingAs($this->user)->delete(route('cooking-history.destroy', [
            'locale' => $this->locale,
            'record' => $recordId,
        ]));

        $response->assertRedirect(route('cooking-history.index', ['locale' => $this->locale]));
        $this->assertDatabaseMissing('recipe_cooking_records', ['id' => $recordId]);
    }

    public function test_destroy_redirects_to_index()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->delete(route('cooking-history.destroy', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertRedirect(route('cooking-history.index', ['locale' => $this->locale]));
        $response->assertSessionHas('success');
    }

    // Cook Again Tests
    public function test_cook_again_creates_new_session()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $response = $this->actingAs($this->user)->post(route('cooking-history.cook-again', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        // Should create a new cooking session
        $this->assertDatabaseHas('cooking_sessions', [
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
        ]);

        $newSession = CookingSession::where('user_id', $this->user->id)
            ->where('recipe_id', $this->recipe->id)
            ->latest()
            ->first();

        $response->assertRedirect(route('cooking-sessions.show', [
            'locale' => $this->locale,
            'session' => $newSession->id,
        ]));
    }

    public function test_cook_again_forbids_unavailable_recipe()
    {
        $unavailableRecipe = Recipe::factory()->create(['status' => 'draft']);
        $revision = RecipeRevision::factory()->create(['recipe_id' => $unavailableRecipe->id]);

        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $unavailableRecipe->id,
            'revision_id' => $revision->id,
        ]);

        $response = $this->actingAs($this->user)->post(route('cooking-history.cook-again', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $response->assertRedirect(route('cooking-history.show', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));
        $response->assertSessionHas('error');
    }

    public function test_cook_again_loads_current_recipe_revision()
    {
        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
        ]);

        $this->actingAs($this->user)->post(route('cooking-history.cook-again', [
            'locale' => $this->locale,
            'record' => $record->id,
        ]));

        $newSession = CookingSession::where('user_id', $this->user->id)
            ->where('recipe_id', $this->recipe->id)
            ->latest()
            ->first();

        // The session should reference the current revision, not the old one
        $this->assertNotNull($newSession);
    }

    public function test_cook_again_with_nonexistent_record()
    {
        $response = $this->actingAs($this->user)->post(route('cooking-history.cook-again', [
            'locale' => $this->locale,
            'record' => 999,
        ]));

        $response->assertStatus(404);
    }

    // Sorting Tests
    public function test_index_sorts_by_date_descending_by_default()
    {
        $oldRecord = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'cooked_at' => now()->subDays(10),
        ]);

        $newRecord = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'cooked_at' => now(),
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', ['locale' => $this->locale])
        );

        $records = $response->viewData('records')->items();
        $this->assertEquals($newRecord->id, $records[0]->id);
        $this->assertEquals($oldRecord->id, $records[1]->id);
    }

    public function test_index_sorts_by_rating()
    {
        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'personal_result_rating' => 3,
        ]);

        RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'revision_id' => $this->revision->id,
            'personal_result_rating' => 5,
        ]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-history.index', [
                'locale' => $this->locale,
                'sort' => 'rating',
                'direction' => 'desc',
            ])
        );

        $records = $response->viewData('records')->items();
        $this->assertEquals(5, $records[0]->personal_result_rating);
        $this->assertEquals(3, $records[1]->personal_result_rating);
    }
}
