<?php

namespace Tests\Feature;

use App\Models\Recipe;
use App\Models\RecipeCookingRecord;
use App\Models\RecipeRevision;
use App\Models\User;
use App\Services\CookingRecordService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RecipeCookingRecordTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Recipe $recipe;

    private RecipeRevision $revision;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->recipe = Recipe::factory()->create(['author_id' => $this->user->id, 'visibility' => 'private']);
        $this->revision = RecipeRevision::factory()->create([
            'recipe_id' => $this->recipe->id,
            'status' => 'published',
            'payload' => ['recipe' => ['title' => 'Test Recipe']],
        ]);
        $this->recipe->update(['current_revision_id' => $this->revision->id]);
    }

    public function test_user_can_create_cooking_record(): void
    {
        $this->actingAs($this->user);

        $cookedAt = now()->subDay();
        $record = app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            null,
            $cookedAt,
            4,
            'Turned out great!',
            4
        );

        $this->assertDatabaseHas('recipe_cooking_records', [
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'recipe_revision_id' => $this->revision->id,
            'personal_result_rating' => 4,
            'private_note' => 'Turned out great!',
            'servings_prepared' => 4,
        ]);
        $this->assertNotNull($record->id);
        $this->assertTrue($record->user_id === $this->user->id);
    }

    public function test_cooking_session_prevents_duplicate_records(): void
    {
        $this->actingAs($this->user);

        $sessionId = Str::uuid();
        $cookedAt = now();

        $record1 = app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            (string) $sessionId,
            $cookedAt,
            3,
            null,
            null
        );

        // Second attempt with same session ID should return existing record
        $record2 = app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            (string) $sessionId,
            $cookedAt,
            5,
            'Different note',
            null
        );

        $this->assertSame($record1->id, $record2->id);
        $this->assertDatabaseCount('recipe_cooking_records', 1);
    }

    public function test_user_can_view_own_cooking_history(): void
    {
        $this->actingAs($this->user);

        app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            null,
            now()->subDays(5),
            4,
            null,
            null
        );

        app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            null,
            now()->subDays(2),
            3,
            null,
            null
        );

        $history = app(CookingRecordService::class)->userHistory($this->user);

        $this->assertCount(2, $history->items());
        // Most recent should be first
        $this->assertSame(3, $history->items()[0]->personal_result_rating);
        $this->assertSame(4, $history->items()[1]->personal_result_rating);
    }

    public function test_count_times_cooked(): void
    {
        $this->actingAs($this->user);

        app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            null,
            now()->subDays(5),
            null,
            null,
            null
        );

        app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            null,
            now()->subDays(2),
            null,
            null,
            null
        );

        $count = app(CookingRecordService::class)->countForRecipe($this->user, $this->recipe->id);

        $this->assertSame(2, $count);
    }

    public function test_last_cooked_date(): void
    {
        $this->actingAs($this->user);

        $old = now()->subDays(10);
        $recent = now()->subDays(1);

        app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            null,
            $old,
            null,
            null,
            null
        );

        app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            null,
            $recent,
            null,
            null,
            null
        );

        $last = app(CookingRecordService::class)->lastForRecipe($this->user, $this->recipe->id);

        $this->assertNotNull($last);
        $this->assertTrue($last->cooked_at->isSameDay($recent));
    }

    public function test_policy_prevents_cross_user_access(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($this->user);

        $record = RecipeCookingRecord::factory()->create([
            'user_id' => $this->user->id,
            'recipe_id' => $this->recipe->id,
            'recipe_revision_id' => $this->revision->id,
        ]);

        $this->actingAs($other);
        $this->assertFalse($other->can('view', $record));
        $this->assertFalse($other->can('update', $record));
        $this->assertFalse($other->can('delete', $record));
    }

    public function test_unverified_email_cannot_create_record(): void
    {
        $unverified = User::factory()->create(['email_verified_at' => null]);
        $this->actingAs($unverified);

        $this->expectException(AuthorizationException::class);

        app(CookingRecordService::class)->create(
            $unverified,
            $this->recipe->id,
            $this->revision->id,
            null,
            now(),
            null,
            null,
            null
        );
    }

    public function test_personal_result_rating_validation(): void
    {
        $this->actingAs($this->user);

        $this->expectException(ValidationException::class);

        app(CookingRecordService::class)->create(
            $this->user,
            $this->recipe->id,
            $this->revision->id,
            null,
            now(),
            6, // Invalid rating
            null,
            null
        );
    }
}
