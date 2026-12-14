<?php

namespace App\Http\Controllers;

use App\Models\RecipeCookingRecord;
use App\Services\CookingRecordPublishingService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;

class CookingRecordPublishingController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private CookingRecordPublishingService $service) {}

    /**
     * Show the "Share my Experience" form for a cooking record.
     */
    public function create(RecipeCookingRecord $record)
    {
        $this->authorize('update', $record);

        return view('cooking.sharing.create', [
            'record' => $record->load(['photos', 'recipe', 'revision']),
            'publicPhotos' => $record->photos()->where('is_published', true)->get(),
        ]);
    }

    /**
     * Publish a review from the cooking record.
     */
    public function storeReview(Request $request, RecipeCookingRecord $record)
    {
        $this->authorize('update', $record);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'review_text' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->service->publishReview(
            auth()->user(),
            $record,
            $validated['rating'],
            $validated['review_text'] ?? null
        );

        return back()->with('success', __('cooking.review_submitted_for_moderation'));
    }

    /**
     * Publish selected photos from the cooking record.
     */
    public function publishPhotos(Request $request, RecipeCookingRecord $record)
    {
        $this->authorize('update', $record);

        $validated = $request->validate([
            'photo_ids' => ['required', 'array', 'min:1'],
            'photo_ids.*' => ['required', 'integer', 'exists:cooking_record_photos,id'],
        ]);

        $this->service->publishPhotos(
            auth()->user(),
            $record,
            $validated['photo_ids']
        );

        return back()->with('success', __('cooking.photos_submitted_for_moderation'));
    }

    /**
     * Unpublish photos (revert to private).
     */
    public function unpublishPhotos(Request $request, RecipeCookingRecord $record)
    {
        $this->authorize('update', $record);

        $validated = $request->validate([
            'photo_ids' => ['required', 'array', 'min:1'],
            'photo_ids.*' => ['required', 'integer', 'exists:cooking_record_photos,id'],
        ]);

        $this->service->unpublishPhotos(
            auth()->user(),
            $record,
            $validated['photo_ids']
        );

        return back()->with('success', __('cooking.photos_made_private'));
    }
}
