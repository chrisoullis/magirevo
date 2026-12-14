<?php

namespace App\Services;

use App\Models\CookingRecordPhoto;
use App\Models\RecipeCookingRecord;
use App\Models\RecipeRating;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CookingRecordPublishingService
{
    /**
     * Publish a review from a cooking record.
     * This explicitly links the cooking record to a new or updated RecipeRating.
     */
    public function publishReview(
        User $user,
        RecipeCookingRecord $record,
        int $rating,
        ?string $reviewText = null
    ): RecipeRating {
        Gate::authorize('update', $record);

        return DB::transaction(function () use ($user, $record, $rating, $reviewText) {
            // Check if review already exists for this recipe
            $existingRating = RecipeRating::where('user_id', $user->id)
                ->where('recipe_id', $record->recipe_id)
                ->first();

            if ($existingRating) {
                // Update existing rating but keep the cooking_record_id from first publication
                $existingRating->update([
                    'rating' => $rating,
                    'review_text' => $reviewText,
                    'review_status' => 'pending',
                ]);

                return $existingRating;
            }

            // Create new rating linked to this cooking record
            return RecipeRating::create([
                'recipe_id' => $record->recipe_id,
                'user_id' => $user->id,
                'cooking_record_id' => $record->id,
                'rating' => $rating,
                'review_text' => $reviewText,
                'review_status' => 'pending',
                'rating_status' => 'active',
            ]);
        });
    }

    /**
     * Publish selected photos from a cooking record.
     */
    public function publishPhotos(
        User $user,
        RecipeCookingRecord $record,
        array $photoIds
    ): void {
        Gate::authorize('update', $record);

        $photos = CookingRecordPhoto::where('cooking_record_id', $record->id)
            ->whereIn('id', $photoIds)
            ->get();

        foreach ($photos as $photo) {
            Gate::authorize('update', $photo);

            $photo->update([
                'is_published' => true,
                'moderation_status' => 'pending',
            ]);
        }
    }

    /**
     * Unpublish selected photos (reverting them to private).
     */
    public function unpublishPhotos(
        User $user,
        RecipeCookingRecord $record,
        array $photoIds
    ): void {
        Gate::authorize('update', $record);

        $photos = CookingRecordPhoto::where('cooking_record_id', $record->id)
            ->whereIn('id', $photoIds)
            ->get();

        foreach ($photos as $photo) {
            Gate::authorize('update', $photo);

            $photo->update([
                'is_published' => false,
                'moderation_status' => 'pending',
            ]);
        }
    }

    /**
     * Get publicly visible photos for a cooking record
     * (published AND approved by moderation).
     */
    public function getPublicPhotos(RecipeCookingRecord $record)
    {
        return $record->photos()
            ->published()
            ->approved()
            ->with('media')
            ->orderBy('created_at', 'asc')
            ->get();
    }

    /**
     * Get all photos visible to owner.
     */
    public function getOwnerPhotos(RecipeCookingRecord $record)
    {
        return $record->photos()
            ->with('media')
            ->orderBy('created_at', 'asc')
            ->get();
    }
}
