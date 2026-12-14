<?php

namespace App\Http\Controllers;

use App\Models\Recipe;
use App\Models\RecipeCookingRecord;
use App\Services\CookingRecordService;
use App\Services\CookingSessionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class RecipeCookingHistoryController extends Controller
{
    public function __construct(
        private CookingRecordService $recordService,
        private CookingSessionService $sessionService,
    ) {}

    /**
     * Display paginated list of user's cooking records with filters and sorting.
     */
    public function index(Request $request, string $locale): View
    {
        if (! auth()->check() || ! auth()->user()->hasVerifiedEmail()) {
            return redirect()->route('login.localized', ['locale' => $locale]);
        }

        $user = auth()->user();

        // Get filters from request
        $filters = $this->getFilters($request);

        // Get paginated records with eager loading to avoid N+1 queries
        $records = RecipeCookingRecord::query()
            ->where('user_id', $user->id)
            ->with(['recipe', 'revision', 'cookingSession'])
            ->when($filters['rating'], fn ($query) => $query->where('personal_result_rating', $filters['rating']))
            ->when($filters['date_from'], fn ($query) => $query->whereDate('cooked_at', '>=', $filters['date_from']))
            ->when($filters['date_to'], fn ($query) => $query->whereDate('cooked_at', '<=', $filters['date_to']))
            ->when($filters['recipe_id'], fn ($query) => $query->where('recipe_id', $filters['recipe_id']))
            ->orderBy($filters['sort_field'], $filters['sort_direction'])
            ->paginate(15)
            ->withQueryString();

        // Get summary stats for sidebar (distinct recipes, total times cooked)
        $stats = [
            'total_recipes_cooked' => RecipeCookingRecord::query()
                ->where('user_id', $user->id)
                ->distinct('recipe_id')
                ->count('recipe_id'),
            'total_times_cooked' => RecipeCookingRecord::query()
                ->where('user_id', $user->id)
                ->count(),
            'this_month' => RecipeCookingRecord::query()
                ->where('user_id', $user->id)
                ->whereYear('cooked_at', now()->year)
                ->whereMonth('cooked_at', now()->month)
                ->count(),
        ];

        // Get list of recipes for filter dropdown (only those with records)
        $recipesForFilter = RecipeCookingRecord::query()
            ->where('user_id', $user->id)
            ->distinct('recipe_id')
            ->join('recipes', 'recipe_cooking_records.recipe_id', '=', 'recipes.id')
            ->select('recipes.id', 'recipes.name')
            ->orderBy('recipes.name')
            ->get();

        return response()->view('cooking.history.index', [
            'locale' => $locale,
            'records' => $records,
            'stats' => $stats,
            'filters' => $filters,
            'recipesForFilter' => $recipesForFilter,
        ]);
    }

    /**
     * Show a single cooking record with full details.
     */
    public function show(string $locale, int $record): View|RedirectResponse
    {
        $record = RecipeCookingRecord::with(['recipe', 'revision', 'user', 'cookingSession'])
            ->findOrFail($record);

        if (! auth()->check() || auth()->id() !== $record->user_id) {
            abort(403);
        }

        return response()->view('cooking.history.show', [
            'locale' => $locale,
            'record' => $record,
        ]);
    }

    /**
     * Display edit form for a cooking record.
     */
    public function edit(string $locale, int $record): View|RedirectResponse
    {
        $record = RecipeCookingRecord::with(['recipe', 'revision'])
            ->findOrFail($record);

        Gate::authorize('update', $record);

        return response()->view('cooking.history.edit', [
            'locale' => $locale,
            'record' => $record,
        ]);
    }

    /**
     * Update a cooking record.
     */
    public function update(Request $request, string $locale, int $record): RedirectResponse
    {
        $record = RecipeCookingRecord::findOrFail($record);

        Gate::authorize('update', $record);

        $validated = $request->validate([
            'cooked_at' => ['required', 'date'],
            'personal_result_rating' => ['nullable', 'integer', 'between:1,5'],
            'private_note' => ['nullable', 'string', 'max:1000'],
            'servings_prepared' => ['nullable', 'numeric', 'min:0.01'],
        ]);

        // Convert date string to DateTime
        $cookedAt = new \DateTime($validated['cooked_at']);

        // Update the record
        $this->recordService->update(
            user: auth()->user(),
            record: $record,
            cookedAt: $cookedAt,
            personalResultRating: $validated['personal_result_rating'],
            privateNote: $validated['private_note'],
            servingsPrepared: $validated['servings_prepared'] ? (float) $validated['servings_prepared'] : null,
        );

        return redirect()
            ->route('cooking-history.show', ['locale' => $locale, 'record' => $record->id])
            ->with('success', __('cooking.record_updated'));
    }

    /**
     * Delete a cooking record after confirmation.
     */
    public function destroy(Request $request, string $locale, int $record): RedirectResponse
    {
        $record = RecipeCookingRecord::findOrFail($record);

        Gate::authorize('delete', $record);

        // Service will handle authorization and cascading
        $this->recordService->delete(auth()->user(), $record);

        return redirect()
            ->route('cooking-history.index', ['locale' => $locale])
            ->with('success', __('cooking.record_deleted'));
    }

    /**
     * Start a "Cook Again" session using existing record as template.
     * Creates a new cooking session on the current recipe revision.
     */
    public function cookAgain(Request $request, string $locale, int $record): RedirectResponse
    {
        $record = RecipeCookingRecord::with(['recipe', 'revision'])->findOrFail($record);

        // User must own the record
        if (auth()->id() !== $record->user_id) {
            abort(403);
        }

        $user = auth()->user();
        $recipe = $record->recipe;

        // Check if recipe is still accessible (not archived/private)
        Gate::authorize('view', $recipe);

        // Check if recipe is still available in current form
        if ($recipe->status !== 'published') {
            return redirect()
                ->route('cooking-history.show', ['locale' => $locale, 'record' => $record->id])
                ->with('error', __('cooking.recipe_no_longer_available'));
        }

        // Start a new cooking session on the current recipe revision
        $session = $this->sessionService->start(
            user: $user,
            recipe: $recipe,
            requestKey: null, // Don't reuse existing sessions; always create fresh
        );

        // Redirect to cooking mode for the new session
        return redirect()->route('cooking-sessions.show', [
            'locale' => $locale,
            'session' => $session->id,
        ]);
    }

    /**
     * Extract filter parameters from request.
     */
    private function getFilters(Request $request): array
    {
        return [
            'rating' => $request->input('rating') ? (int) $request->input('rating') : null,
            'date_from' => $request->input('date_from') ? $request->input('date_from') : null,
            'date_to' => $request->input('date_to') ? $request->input('date_to') : null,
            'recipe_id' => $request->input('recipe_id') ? (int) $request->input('recipe_id') : null,
            'sort_field' => $this->getSortField($request->input('sort')),
            'sort_direction' => $request->input('direction', 'desc') === 'asc' ? 'asc' : 'desc',
        ];
    }

    /**
     * Map sort parameter to database column.
     */
    private function getSortField(string $sort = 'date'): string
    {
        return match ($sort) {
            'rating' => 'personal_result_rating',
            'times_cooked' => 'recipe_id', // Will need subquery or service method
            default => 'cooked_at',
        };
    }
}
