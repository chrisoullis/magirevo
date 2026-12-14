<?php

namespace App\Http\Controllers;

use App\Models\Recipe;
use App\Services\CookingRecordPublishingService;
use Illuminate\Http\Request;

class CookingRecordPhotoGalleryController extends Controller
{
    public function __construct(private CookingRecordPublishingService $service) {}

    /**
     * Display public approved photos for a recipe.
     */
    public function index(Recipe $recipe, Request $request)
    {
        $locale = $request->route('locale') ?? app()->getLocale();

        $photos = $recipe->cookingRecords()
            ->published()
            ->with(['photos' => function ($query) {
                $query->published()->approved()->with('media');
            }])
            ->get()
            ->flatMap(fn ($record) => $record->photos)
            ->sortByDesc('created_at');

        return view('cooking.gallery.index', [
            'recipe' => $recipe,
            'photos' => $photos,
            'totalPhotos' => $photos->count(),
        ]);
    }

    /**
     * Display a single approved photo.
     */
    public function show(Recipe $recipe, $photoId)
    {
        $photo = $recipe->cookingRecords()
            ->published()
            ->with(['photos' => function ($query) use ($photoId) {
                $query->published()->approved()->where('id', $photoId);
            }])
            ->get()
            ->flatMap(fn ($record) => $record->photos)
            ->first();

        if (! $photo) {
            abort(404);
        }

        return view('cooking.gallery.show', [
            'recipe' => $recipe,
            'photo' => $photo,
        ]);
    }
}
