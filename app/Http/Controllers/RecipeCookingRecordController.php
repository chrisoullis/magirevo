<?php

namespace App\Http\Controllers;

use App\Models\CookingSession;
use App\Models\Recipe;
use App\Models\RecipeCookingRecord;
use App\Services\CookingRecordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class RecipeCookingRecordController extends Controller
{
    public function create(Request $request, string $locale, int $recipe): View|RedirectResponse
    {
        $recipe = Recipe::query()->findOrFail($recipe);

        if (! auth()->check() || ! auth()->user()->hasVerifiedEmail()) {
            return redirect()->route('login.localized', ['locale' => $locale])
                ->with('url.intended', route('recipes.show', ['locale' => $locale, 'slug' => $recipe->slug]));
        }

        Gate::authorize('create', RecipeCookingRecord::class);

        $cookingSession = null;
        $cookedAt = null;
        $servingsPrepared = null;
        $recipeRevisionId = $recipe->current_revision_id;

        // If coming from completed cooking session, load session data
        if ($request->query('session_id')) {
            $sessionId = $request->query('session_id');
            if (Str::isUuid($sessionId)) {
                $cookingSession = CookingSession::query()
                    ->where('user_id', auth()->id())
                    ->where('id', $sessionId)
                    ->where('status', 'completed')
                    ->with(['revision'])
                    ->first();

                if ($cookingSession && $cookingSession->recipe_id === $recipe->id) {
                    // Use session's completed time as cooked_at, or today if completed time unavailable
                    $cookedAt = $cookingSession->updated_at->toDateString();
                    $servingsPrepared = $cookingSession->servings;
                    $recipeRevisionId = $cookingSession->recipe_revision_id;

                    // Check if a record already exists for this session
                    $existingRecord = RecipeCookingRecord::query()
                        ->where('user_id', auth()->id())
                        ->where('cooking_session_id', $cookingSession->id)
                        ->first();

                    if ($existingRecord) {
                        // Record already created; redirect to edit it
                        return redirect()->route('cooking-records.edit', [
                            'locale' => $locale,
                            'record' => $existingRecord->id,
                        ]);
                    }
                }
            }
        }

        return response()->view('cooking.records.create', [
            'recipe' => $recipe,
            'locale' => $locale,
            'cookingSession' => $cookingSession,
            'cookedAt' => $cookedAt,
            'servingsPrepared' => $servingsPrepared,
            'recipeRevisionId' => $recipeRevisionId,
        ]);
    }

    public function store(Request $request, string $locale, int $recipe, CookingRecordService $service): RedirectResponse
    {
        $recipe = Recipe::query()->findOrFail($recipe);

        $data = $request->validate([
            'recipe_revision_id' => ['required', 'integer', 'exists:recipe_revisions,id'],
            'cooking_session_id' => ['nullable', 'uuid', 'exists:cooking_sessions,id'],
            'cooked_at' => ['required', 'date'],
            'personal_result_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'private_note' => ['nullable', 'string', 'max:1000'],
            'servings_prepared' => ['nullable', 'numeric', 'min:0.01', 'max:1000'],
        ]);

        Gate::authorize('create', RecipeCookingRecord::class);

        try {
            $record = $service->create(
                auth()->user(),
                $recipe->id,
                (int) $data['recipe_revision_id'],
                $data['cooking_session_id'] ?? null,
                new \DateTime($data['cooked_at']),
                $data['personal_result_rating'] ? (int) $data['personal_result_rating'] : null,
                $data['private_note'] ?? null,
                $data['servings_prepared'] ? (float) $data['servings_prepared'] : null
            );

            return redirect()->route('recipes.show', ['locale' => $locale, 'slug' => $recipe->slug])
                ->with('success', __('cooking.record_created'));
        } catch (\Exception $e) {
            return back()
                ->withInput()
                ->withErrors(['error' => __('cooking.record_error')]);
        }
    }

    public function edit(Request $request, string $locale, int $record): View|RedirectResponse
    {
        $record = RecipeCookingRecord::query()->findOrFail($record);

        Gate::authorize('update', $record);

        return response()->view('cooking.records.edit', [
            'record' => $record,
            'recipe' => $record->recipe,
            'locale' => $locale,
        ]);
    }

    public function update(Request $request, string $locale, int $record, CookingRecordService $service): RedirectResponse
    {
        $record = RecipeCookingRecord::query()->findOrFail($record);

        Gate::authorize('update', $record);

        $data = $request->validate([
            'cooked_at' => ['required', 'date'],
            'personal_result_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'private_note' => ['nullable', 'string', 'max:1000'],
            'servings_prepared' => ['nullable', 'numeric', 'min:0.01', 'max:1000'],
        ]);

        try {
            $service->update(
                auth()->user(),
                $record->id,
                new \DateTime($data['cooked_at']),
                $data['personal_result_rating'] ? (int) $data['personal_result_rating'] : null,
                $data['private_note'] ?? null,
                $data['servings_prepared'] ? (float) $data['servings_prepared'] : null
            );

            return redirect()->route('recipes.show', ['locale' => $locale, 'slug' => $record->recipe->slug])
                ->with('success', __('cooking.record_updated'));
        } catch (\Exception $e) {
            return back()
                ->withInput()
                ->withErrors(['error' => __('cooking.record_error')]);
        }
    }

    public function destroy(Request $request, string $locale, int $record, CookingRecordService $service): RedirectResponse
    {
        $record = RecipeCookingRecord::query()->findOrFail($record);

        Gate::authorize('delete', $record);

        $recipe = $record->recipe;

        try {
            $service->delete(auth()->user(), $record->id);

            return redirect()->route('recipes.show', ['locale' => $locale, 'slug' => $recipe->slug])
                ->with('success', __('cooking.record_deleted'));
        } catch (\Exception $e) {
            return back()
                ->withErrors(['error' => __('cooking.record_error')]);
        }
    }
}
