<?php

namespace Tests\Feature;

use App\Models\CookingRecordPhoto;
use App\Models\RecipeCookingRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CookingRecordPublishingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private RecipeCookingRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->verified()->create();
        $this->record = RecipeCookingRecord::factory()->for($this->user)->create();
    }

    // Authorization tests
    public function test_user_can_access_share_form_for_own_record(): void
    {
        $response = $this->actingAs($this->user)
            ->get(route('cooking-records.share', ['locale' => 'en', 'record' => $this->record->id]));

        $response->assertStatus(200);
        $response->assertViewIs('cooking.sharing.create');
    }

    public function test_user_cannot_access_share_form_for_others_record(): void
    {
        $other_user = User::factory()->verified()->create();
        $other_record = RecipeCookingRecord::factory()->for($other_user)->create();

        $response = $this->actingAs($this->user)
            ->get(route('cooking-records.share', ['locale' => 'en', 'record' => $other_record->id]));

        $response->assertStatus(403);
    }

    // Review publishing tests
    public function test_user_can_publish_review_for_cooking_record(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('cooking-records.review.store', ['locale' => 'en', 'record' => $this->record->id]), [
                'rating' => 5,
                'review_text' => 'This recipe turned out amazing!',
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('recipe_ratings', [
            'recipe_id' => $this->record->recipe_id,
            'user_id' => $this->user->id,
            'cooking_record_id' => $this->record->id,
            'rating' => 5,
            'review_text' => 'This recipe turned out amazing!',
            'review_status' => 'pending',
        ]);
    }

    public function test_review_requires_valid_rating(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('cooking-records.review.store', ['locale' => 'en', 'record' => $this->record->id]), [
                'rating' => 10,
                'review_text' => 'Invalid rating',
            ]);

        $response->assertSessionHasErrors(['rating']);
    }

    public function test_review_text_has_maximum_length(): void
    {
        $long_text = str_repeat('a', 2001);

        $response = $this->actingAs($this->user)
            ->post(route('cooking-records.review.store', ['locale' => 'en', 'record' => $this->record->id]), [
                'rating' => 5,
                'review_text' => $long_text,
            ]);

        $response->assertSessionHasErrors(['review_text']);
    }

    // Photo publishing tests
    public function test_user_can_publish_photos(): void
    {
        $photo = CookingRecordPhoto::factory()
            ->for($this->record)
            ->create(['is_published' => false]);

        $response = $this->actingAs($this->user)
            ->post(route('cooking-records.photos.publish', ['locale' => 'en', 'record' => $this->record->id]), [
                'photo_ids' => [$photo->id],
            ]);

        $response->assertRedirect();

        $photo->refresh();
        $this->assertTrue($photo->is_published);
        $this->assertEquals('pending', $photo->moderation_status);
    }

    public function test_user_can_unpublish_photos(): void
    {
        $photo = CookingRecordPhoto::factory()
            ->for($this->record)
            ->create(['is_published' => true]);

        $response = $this->actingAs($this->user)
            ->post(route('cooking-records.photos.unpublish', ['locale' => 'en', 'record' => $this->record->id]), [
                'photo_ids' => [$photo->id],
            ]);

        $response->assertRedirect();

        $photo->refresh();
        $this->assertFalse($photo->is_published);
    }

    public function test_cannot_publish_photos_for_other_users_record(): void
    {
        $other_user = User::factory()->verified()->create();
        $other_record = RecipeCookingRecord::factory()->for($other_user)->create();
        $photo = CookingRecordPhoto::factory()
            ->for($other_record)
            ->create(['is_published' => false]);

        $response = $this->actingAs($this->user)
            ->post(route('cooking-records.photos.publish', ['locale' => 'en', 'record' => $other_record->id]), [
                'photo_ids' => [$photo->id],
            ]);

        $response->assertStatus(403);
    }
}
