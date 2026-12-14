<?php

namespace Tests\Feature;

use App\Models\RecipeRating;
use App\Models\RecipeRatingReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecipeRatingReplyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private RecipeRating $rating;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->verified()->create();
        $this->rating = RecipeRating::factory()
            ->create(['review_status' => 'published', 'review_text' => 'Great recipe!']);
    }

    // Reply creation tests
    public function test_verified_user_can_reply_to_published_review(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('recipe-ratings.replies.store', ['locale' => 'en', 'rating' => $this->rating->id]), [
                'reply_text' => 'Thanks for sharing your thoughts!',
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('recipe_rating_replies', [
            'recipe_rating_id' => $this->rating->id,
            'user_id' => $this->user->id,
            'reply_text' => 'Thanks for sharing your thoughts!',
            'status' => 'published',
        ]);
    }

    public function test_reply_requires_minimum_length(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('recipe-ratings.replies.store', ['locale' => 'en', 'rating' => $this->rating->id]), [
                'reply_text' => 'Hi',
            ]);

        $response->assertSessionHasErrors(['reply_text']);
    }

    public function test_reply_requires_maximum_length(): void
    {
        $long_text = str_repeat('a', 2001);

        $response = $this->actingAs($this->user)
            ->post(route('recipe-ratings.replies.store', ['locale' => 'en', 'rating' => $this->rating->id]), [
                'reply_text' => $long_text,
            ]);

        $response->assertSessionHasErrors(['reply_text']);
    }

    public function test_cannot_reply_to_unpublished_review(): void
    {
        $unpublished = RecipeRating::factory()
            ->create(['review_status' => 'pending']);

        $response = $this->actingAs($this->user)
            ->post(route('recipe-ratings.replies.store', ['locale' => 'en', 'rating' => $unpublished->id]), [
                'reply_text' => 'This should fail',
            ]);

        $this->assertInstanceOf(\InvalidArgumentException::class, $response->exception ?? null);
    }

    // Reply update tests
    public function test_reply_author_can_update_reply(): void
    {
        $reply = RecipeRatingReply::factory()
            ->for($this->rating, 'rating')
            ->for($this->user)
            ->create();

        $response = $this->actingAs($this->user)
            ->patch(route('recipe-rating-replies.update', ['locale' => 'en', 'reply' => $reply->id]), [
                'reply_text' => 'Updated reply text',
            ]);

        $response->assertRedirect();

        $reply->refresh();
        $this->assertEquals('Updated reply text', $reply->reply_text);
    }

    public function test_other_user_cannot_update_reply(): void
    {
        $other_user = User::factory()->verified()->create();
        $reply = RecipeRatingReply::factory()
            ->for($this->rating, 'rating')
            ->for($this->user)
            ->create();

        $response = $this->actingAs($other_user)
            ->patch(route('recipe-rating-replies.update', ['locale' => 'en', 'reply' => $reply->id]), [
                'reply_text' => 'Hacked!',
            ]);

        $response->assertStatus(403);
    }

    // Reply deletion tests
    public function test_reply_author_can_delete_reply(): void
    {
        $reply = RecipeRatingReply::factory()
            ->for($this->rating, 'rating')
            ->for($this->user)
            ->create();

        $response = $this->actingAs($this->user)
            ->delete(route('recipe-rating-replies.destroy', ['locale' => 'en', 'reply' => $reply->id]));

        $response->assertRedirect();

        $this->assertSoftDeleted('recipe_rating_replies', ['id' => $reply->id]);
    }

    public function test_other_user_cannot_delete_reply(): void
    {
        $other_user = User::factory()->verified()->create();
        $reply = RecipeRatingReply::factory()
            ->for($this->rating, 'rating')
            ->for($this->user)
            ->create();

        $response = $this->actingAs($other_user)
            ->delete(route('recipe-rating-replies.destroy', ['locale' => 'en', 'reply' => $reply->id]));

        $response->assertStatus(403);
    }
}
