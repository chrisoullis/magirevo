<?php

namespace Tests\Feature;

use App\Models\CookingSession;
use App\Models\Recipe;
use App\Models\RecipeCookingRecord;
use App\Models\RecipeRevision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecipeCookingRecordControllerTest extends TestCase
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

        $this->recipe = Recipe::factory()->create();
        $this->revision = RecipeRevision::factory()->create(['recipe_id' => $this->recipe->id]);
        $this->recipe->update(['current_revision_id' => $this->revision->id]);
    }

    public function test_create_view_requires_authentication()
    {
        $response = $this->get(route('cooking-records.create', ['locale' => $this->locale, 'recipe' => $this->recipe->id]));
        $response->assertRedirect(route('login.localized', ['locale' => $this->locale]));
    }

    public function test_create_view_requires_verified_email()
    {
        $unverifiedUser = User::factory()->create(['email_verified_at' => null]);
        $response = $this->actingAs($unverifiedUser)->get(
            route('cooking-records.create', ['locale' => $this->locale, 'recipe' => $this->recipe->id])
        );
        $response->assertRedirect(route('login.localized', ['locale' => $this->locale]));
    }

    public function test_create_view_shows_form()
    {
        $response = $this->actingAs($this->user)->get(
            route('cooking-records.create', ['locale' => $this->locale, 'recipe' => $this->recipe->id])
        );

        $response->assertViewHas('recipe');
        $response->assertViewHas('locale');
        $response->assertViewHas('recipeRevisionId', $this->recipe->current_revision_id);
    }

    public function test_store_creates_cooking_record()
    {
        $data = [
            'recipe_revision_id' => $this->revision->id,
            'cooked_at' => now()->toDateString(),
            'personal_result_rating' => 4,
            'private_note' => 'Test note',
            'servings_prepared' => '2.5',
        ];

        $response = $this->actingAs($this->user)->post(
            route('cooking-records.store', ['locale' => $this->locale, 'recipe' => $this->recipe->id]),
            $data
        );

        $this->assertDatabaseHas('recipe_cooking_records', [
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'personal_result_rating' => 4,
        ]);
        $response->assertRedirect(route('recipes.show', ['locale' => $this->locale, 'slug' => $this->recipe->slug]));
        $response->assertSessionHas('success');
    }

    public function test_store_requires_recipe_revision()
    {
        $data = [
            'recipe_revision_id' => 999,
            'cooked_at' => now()->toDateString(),
        ];

        $response = $this->actingAs($this->user)->post(
            route('cooking-records.store', ['locale' => $this->locale, 'recipe' => $this->recipe->id]),
            $data
        );

        $response->assertSessionHasErrors('recipe_revision_id');
    }

    public function test_store_requires_cooked_date()
    {
        $data = [
            'recipe_revision_id' => $this->revision->id,
        ];

        $response = $this->actingAs($this->user)->post(
            route('cooking-records.store', ['locale' => $this->locale, 'recipe' => $this->recipe->id]),
            $data
        );

        $response->assertSessionHasErrors('cooked_at');
    }

    public function test_store_validates_rating_range()
    {
        $data = [
            'recipe_revision_id' => $this->revision->id,
            'cooked_at' => now()->toDateString(),
            'personal_result_rating' => 10,
        ];

        $response = $this->actingAs($this->user)->post(
            route('cooking-records.store', ['locale' => $this->locale, 'recipe' => $this->recipe->id]),
            $data
        );

        $response->assertSessionHasErrors('personal_result_rating');
    }

    public function test_edit_view_requires_ownership()
    {
        $record = RecipeCookingRecord::factory()->create(['user_id' => $this->user->id]);

        $response = $this->actingAs($this->otherUser)->get(
            route('cooking-records.edit', ['locale' => $this->locale, 'record' => $record->id])
        );

        $response->assertForbidden();
    }

    public function test_edit_view_shows_form()
    {
        $record = RecipeCookingRecord::factory()->create(['user_id' => $this->user->id, 'recipe_id' => $this->recipe->id]);

        $response = $this->actingAs($this->user)->get(
            route('cooking-records.edit', ['locale' => $this->locale, 'record' => $record->id])
        );

        $response->assertViewHas('record', $record);
        $response->assertViewHas('recipe', $this->recipe);
    }

    public function test_update_modifies_record()
    {
        $record = RecipeCookingRecord::factory()->create(['user_id' => $this->user->id, 'recipe_id' => $this->recipe->id]);

        $data = [
            'cooked_at' => '2026-12-20',
            'personal_result_rating' => 5,
            'private_note' => 'Updated note',
            'servings_prepared' => '3',
        ];

        $response = $this->actingAs($this->user)->patch(
            route('cooking-records.update', ['locale' => $this->locale, 'record' => $record->id]),
            $data
        );

        $this->assertDatabaseHas('recipe_cooking_records', [
            'id' => $record->id,
            'personal_result_rating' => 5,
        ]);
        $response->assertRedirect(route('recipes.show', ['locale' => $this->locale, 'slug' => $this->recipe->slug]));
        $response->assertSessionHas('success');
    }

    public function test_update_requires_ownership()
    {
        $record = RecipeCookingRecord::factory()->create(['user_id' => $this->user->id]);

        $response = $this->actingAs($this->otherUser)->patch(
            route('cooking-records.update', ['locale' => $this->locale, 'record' => $record->id]),
            ['cooked_at' => now()->toDateString()]
        );

        $response->assertForbidden();
    }

    public function test_destroy_deletes_record()
    {
        $record = RecipeCookingRecord::factory()->create(['user_id' => $this->user->id, 'recipe_id' => $this->recipe->id]);

        $response = $this->actingAs($this->user)->delete(
            route('cooking-records.destroy', ['locale' => $this->locale, 'record' => $record->id])
        );

        $this->assertDatabaseMissing('recipe_cooking_records', ['id' => $record->id]);
        $response->assertRedirect(route('recipes.show', ['locale' => $this->locale, 'slug' => $this->recipe->slug]));
        $response->assertSessionHas('success');
    }

    public function test_destroy_requires_ownership()
    {
        $record = RecipeCookingRecord::factory()->create(['user_id' => $this->user->id]);

        $response = $this->actingAs($this->otherUser)->delete(
            route('cooking-records.destroy', ['locale' => $this->locale, 'record' => $record->id])
        );

        $response->assertForbidden();
        $this->assertDatabaseHas('recipe_cooking_records', ['id' => $record->id]);
    }

    // Stage 3 tests: Cooking Mode completion integration
    public function test_create_view_with_completed_cooking_session()
    {
        $session = CookingSession::factory()
            ->for($this->user)
            ->for($this->recipe)
            ->create(['recipe_revision_id' => $this->revision->id, 'status' => 'completed', 'servings' => '2.5']);

        $response = $this->actingAs($this->user)
            ->get(route('cooking-records.create', ['locale' => $this->locale, 'recipe' => $this->recipe->id], false).'?session_id='.$session->id);

        $response->assertViewHas('cookingSession', fn ($loaded) => $loaded?->id === $session->id)
            ->assertViewHas('cookedAt', fn ($date) => $date !== null)
            ->assertViewHas('servingsPrepared', '2.5')
            ->assertViewHas('recipeRevisionId', $this->revision->id);
    }

    public function test_create_view_redirects_to_edit_if_record_already_exists()
    {
        $session = CookingSession::factory()
            ->for($this->user)
            ->for($this->recipe)
            ->create(['status' => 'completed']);
        $existingRecord = RecipeCookingRecord::factory()
            ->for($this->user)
            ->for($this->recipe)
            ->create(['cooking_session_id' => $session->id]);

        $response = $this->actingAs($this->user)
            ->get(route('cooking-records.create', ['locale' => $this->locale, 'recipe' => $this->recipe->id], false).'?session_id='.$session->id);

        $response->assertRedirect(route('cooking-records.edit', ['locale' => $this->locale, 'record' => $existingRecord->id], false));
    }

    public function test_create_view_ignores_invalid_session_uuid()
    {
        $response = $this->actingAs($this->user)
            ->get(route('cooking-records.create', ['locale' => $this->locale, 'recipe' => $this->recipe->id], false).'?session_id=not-a-uuid');

        $response->assertOk()
            ->assertViewHas('cookingSession', null);
    }

    public function test_store_with_completed_session_prevents_duplicates()
    {
        $session = CookingSession::factory()
            ->for($this->user)
            ->for($this->recipe)
            ->create(['status' => 'completed']);

        $data = [
            'recipe_revision_id' => $this->revision->id,
            'cooking_session_id' => $session->id,
            'cooked_at' => '2026-12-13',
            'personal_result_rating' => 4,
            'private_note' => 'First attempt',
            'servings_prepared' => '2',
        ];

        // First submission should create record
        $this->actingAs($this->user)
            ->post(route('cooking-records.store', ['locale' => $this->locale, 'recipe' => $this->recipe->id], false), $data)
            ->assertRedirect();

        $firstRecord = RecipeCookingRecord::where('cooking_session_id', $session->id)->first();
        $this->assertNotNull($firstRecord);

        // Second submission with same session should return existing record (idempotent)
        $this->actingAs($this->user)
            ->post(route('cooking-records.store', ['locale' => $this->locale, 'recipe' => $this->recipe->id], false), $data)
            ->assertRedirect();

        $allRecords = RecipeCookingRecord::where('cooking_session_id', $session->id)->get();
        $this->assertCount(1, $allRecords);
        $this->assertEquals($firstRecord->id, $allRecords->first()->id);
    }

    public function test_store_converts_date_and_types_correctly()
    {
        $data = [
            'recipe_revision_id' => $this->revision->id,
            'cooked_at' => '2026-12-13',
            'personal_result_rating' => '5',
            'private_note' => 'Delicious!',
            'servings_prepared' => '2.75',
        ];

        $this->actingAs($this->user)
            ->post(route('cooking-records.store', ['locale' => $this->locale, 'recipe' => $this->recipe->id], false), $data)
            ->assertRedirect();

        $record = RecipeCookingRecord::latest()->first();
        $this->assertEquals('2026-12-13', $record->cooked_at->toDateString());
        $this->assertSame(5, $record->personal_result_rating);
        $this->assertSame(2.75, $record->servings_prepared);
        $this->assertEquals('Delicious!', $record->private_note);
    }

    public function test_update_converts_date_and_types_correctly()
    {
        $record = RecipeCookingRecord::factory()->for($this->user)->create(['cooked_at' => '2026-12-10']);

        $data = [
            'cooked_at' => '2026-12-13',
            'personal_result_rating' => '3',
            'private_note' => 'Updated note',
            'servings_prepared' => '1.5',
        ];

        $this->actingAs($this->user)
            ->patch(route('cooking-records.update', ['locale' => $this->locale, 'record' => $record->id], false), $data)
            ->assertRedirect();

        $record->refresh();
        $this->assertEquals('2026-12-13', $record->cooked_at->toDateString());
        $this->assertSame(3, $record->personal_result_rating);
        $this->assertSame(1.5, $record->servings_prepared);
        $this->assertEquals('Updated note', $record->private_note);
    }

    public function test_cooking_session_completion_flow()
    {
        $session = CookingSession::factory()
            ->for($this->user)
            ->for($this->recipe)
            ->create(['status' => 'completed', 'servings' => '2.5']);

        // 1. User clicks "I Made It" button after session completion
        $response = $this->actingAs($this->user)
            ->get(route('cooking-records.create', ['locale' => $this->locale, 'recipe' => $this->recipe->id], false).'?session_id='.$session->id);

        $response->assertViewHas('cookingSession');
        $response->assertViewHas('cookedAt');

        // 2. Form is prefilled with session data
        $recordData = [
            'recipe_revision_id' => $this->revision->id,
            'cooking_session_id' => $session->id,
            'cooked_at' => $session->updated_at->toDateString(),
            'personal_result_rating' => 5,
            'private_note' => 'Successfully completed',
            'servings_prepared' => '2.5',
        ];

        // 3. User submits the form
        $this->actingAs($this->user)
            ->post(route('cooking-records.store', ['locale' => $this->locale, 'recipe' => $this->recipe->id], false), $recordData)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        // 4. Record is created with session reference
        $this->assertDatabaseHas('recipe_cooking_records', [
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'cooking_session_id' => $session->id,
            'personal_result_rating' => 5,
        ]);
    }
}
