<?php

namespace App\Services;

use App\Models\RecipeRating;
use App\Models\RecipeRatingReply;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RecipeRatingReplyService
{
    /**
     * Create a reply to a published review.
     */
    public function create(
        User $user,
        RecipeRating $rating,
        string $replyText
    ): RecipeRatingReply {
        Gate::authorize('create', RecipeRatingReply::class);

        // Only allow replies to published reviews
        if ($rating->review_status !== 'published') {
            throw new \InvalidArgumentException('Can only reply to published reviews');
        }

        return DB::transaction(function () use ($user, $rating, $replyText) {
            return RecipeRatingReply::create([
                'recipe_rating_id' => $rating->id,
                'user_id' => $user->id,
                'reply_text' => $replyText,
                'status' => 'published',
            ]);
        });
    }

    /**
     * Update a reply (owner only).
     */
    public function update(
        User $user,
        RecipeRatingReply $reply,
        string $replyText
    ): RecipeRatingReply {
        Gate::authorize('update', $reply);

        $reply->update([
            'reply_text' => $replyText,
        ]);

        return $reply->refresh();
    }

    /**
     * Delete a reply (owner only).
     */
    public function delete(
        User $user,
        RecipeRatingReply $reply
    ): void {
        Gate::authorize('delete', $reply);
        $reply->delete();
    }

    /**
     * Get published replies for a rating.
     */
    public function getPublishedReplies(RecipeRating $rating)
    {
        return $rating->replies()
            ->published()
            ->with('user')
            ->orderBy('created_at', 'asc')
            ->get();
    }

    /**
     * Get all replies for a rating (admin view).
     */
    public function getAllReplies(RecipeRating $rating)
    {
        return $rating->replies()
            ->with('user')
            ->orderBy('created_at', 'asc')
            ->get();
    }
}
