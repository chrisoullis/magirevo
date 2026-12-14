<?php

namespace App\Services;

use App\Models\Recipe;
use App\Models\RecipeCookingRecord;
use App\Models\RecipeRevision;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class CookingRecordService
{
    public function __construct(private RecipeAccessService $access) {}

    /**
     * Create a new cooking record for a user. Prevents duplicate records per cooking session.
     */
    public function create(
        User $actor,
        int $recipeId,
        int $revisionId,
        ?string $cookingSessionId,
        \DateTime $cookedAt,
        ?int $personalResultRating,
        ?string $privateNote,
        ?float $servingsPrepared,
    ): RecipeCookingRecord {
        Validator::make([
            'recipe_id' => $recipeId,
            'revision_id' => $revisionId,
            'personal_result_rating' => $personalResultRating,
            'servings_prepared' => $servingsPrepared,
        ], [
            'recipe_id' => ['required', 'integer', 'exists:recipes,id'],
            'revision_id' => ['required', 'integer', 'exists:recipe_revisions,id'],
            'personal_result_rating' => ['nullable', 'integer', 'between:1,5'],
            'servings_prepared' => ['nullable', 'numeric', 'min:0.01'],
        ])->validate();

        return DB::transaction(function () use (
            $actor,
            $recipeId,
            $revisionId,
            $cookingSessionId,
            $cookedAt,
            $personalResultRating,
            $privateNote,
            $servingsPrepared,
        ): RecipeCookingRecord {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasVerifiedEmail(), 403);

            $recipe = Recipe::query()->lockForUpdate()->findOrFail($recipeId);
            abort_unless(Gate::forUser($actor)->allows('view', $recipe), 404);

            $revision = RecipeRevision::query()->findOrFail($revisionId);
            abort_unless($revision->recipe_id === $recipeId, 409);

            // If cooking session is provided, ensure uniqueness (one record per session)
            if ($cookingSessionId !== null) {
                if (RecipeCookingRecord::query()
                    ->where('user_id', $actor->id)
                    ->where('cooking_session_id', $cookingSessionId)
                    ->exists()
                ) {
                    return RecipeCookingRecord::query()
                        ->where('user_id', $actor->id)
                        ->where('cooking_session_id', $cookingSessionId)
                        ->lockForUpdate()
                        ->firstOrFail();
                }
            }

            $record = (new RecipeCookingRecord)->forceFill([
                'user_id' => $actor->id,
                'recipe_id' => $recipeId,
                'recipe_revision_id' => $revisionId,
                'cooking_session_id' => $cookingSessionId,
                'cooked_at' => $cookedAt,
                'personal_result_rating' => $personalResultRating,
                'private_note' => $privateNote,
                'servings_prepared' => $servingsPrepared,
            ]);

            abort_unless(Gate::forUser($actor)->allows('create', $record), 403);
            $record->save();

            app(AnalyticsTracker::class)->feature('cooking_record_created');

            return $record;
        });
    }

    /**
     * Update an existing cooking record.
     * Accepts either int recordId or RecipeCookingRecord object.
     */
    public function update(
        User $actor,
        RecipeCookingRecord|int $record,
        \DateTime $cookedAt,
        ?int $personalResultRating = null,
        ?string $privateNote = null,
        ?float $servingsPrepared = null,
    ): RecipeCookingRecord {
        Validator::make([
            'personal_result_rating' => $personalResultRating,
            'servings_prepared' => $servingsPrepared,
        ], [
            'personal_result_rating' => ['nullable', 'integer', 'between:1,5'],
            'servings_prepared' => ['nullable', 'numeric', 'min:0.01'],
        ])->validate();

        return DB::transaction(function () use (
            $actor,
            $record,
            $cookedAt,
            $personalResultRating,
            $privateNote,
            $servingsPrepared,
        ): RecipeCookingRecord {
            if ($record instanceof RecipeCookingRecord) {
                $model = RecipeCookingRecord::query()->lockForUpdate()->findOrFail($record->id);
            } else {
                $model = RecipeCookingRecord::query()->lockForUpdate()->findOrFail($record);
            }

            abort_unless($model->user_id === $actor->id, 403);

            $model->fill([
                'cooked_at' => $cookedAt,
                'personal_result_rating' => $personalResultRating,
                'private_note' => $privateNote,
                'servings_prepared' => $servingsPrepared,
            ]);

            abort_unless(Gate::forUser($actor)->allows('update', $model), 403);
            $model->save();

            app(AnalyticsTracker::class)->feature('cooking_record_updated');

            return $model;
        });
    }

    /**
     * Delete a cooking record owned by the user.
     */
    public function delete(User $actor, RecipeCookingRecord|int $record): bool
    {
        if ($record instanceof RecipeCookingRecord) {
            $recordModel = $record;
        } else {
            $recordModel = RecipeCookingRecord::query()->findOrFail($record);
        }

        abort_unless($recordModel->user_id === $actor->id, 403);
        abort_unless(Gate::forUser($actor)->allows('delete', $recordModel), 403);

        app(AnalyticsTracker::class)->feature('cooking_record_deleted');

        return $recordModel->delete();
    }

    /**
     * Get user's cooking history for a specific recipe, ordered by most recent.
     */
    public function forRecipe(User $actor, int $recipeId, int $limit = 100): LengthAwarePaginator
    {
        $recipe = Recipe::query()->findOrFail($recipeId);
        abort_unless(Gate::forUser($actor)->allows('view', $recipe), 404);

        return RecipeCookingRecord::query()
            ->where('user_id', $actor->id)
            ->where('recipe_id', $recipeId)
            ->with(['revision', 'recipe'])
            ->orderByDesc('cooked_at')
            ->paginate($limit);
    }

    /**
     * Get user's complete cooking history, paginated.
     */
    public function userHistory(User $actor, int $perPage = 20): LengthAwarePaginator
    {
        return RecipeCookingRecord::query()
            ->where('user_id', $actor->id)
            ->with(['recipe', 'revision'])
            ->orderByDesc('cooked_at')
            ->paginate($perPage);
    }

    /**
     * Get count of times a user has cooked a specific recipe.
     */
    public function countForRecipe(User $actor, int $recipeId): int
    {
        return RecipeCookingRecord::query()
            ->where('user_id', $actor->id)
            ->where('recipe_id', $recipeId)
            ->count();
    }

    /**
     * Get the most recent cooking record for a recipe.
     */
    public function lastForRecipe(User $actor, int $recipeId): ?RecipeCookingRecord
    {
        return RecipeCookingRecord::query()
            ->where('user_id', $actor->id)
            ->where('recipe_id', $recipeId)
            ->with(['revision'])
            ->orderByDesc('cooked_at')
            ->first();
    }

    /**
     * Get all recipes a user has cooked, with counts and last cooked date.
     */
    public function cookedRecipesSummary(User $actor): Builder
    {
        return Recipe::query()
            ->select('recipes.*')
            ->withCount(['cookingRecords' => function (Builder $q) {
                $q->where('user_id', $actor->id);
            }])
            ->where(function (Builder $q) use ($actor) {
                $q->whereExists(function (\Illuminate\Database\Query\Builder $subq) use ($actor) {
                    $subq->selectRaw('1')
                        ->from('recipe_cooking_records')
                        ->whereColumn('recipe_cooking_records.recipe_id', 'recipes.id')
                        ->where('recipe_cooking_records.user_id', $actor->id);
                });
            })
            ->orderByDesc('cooked_at')
            ->with([
                'cookingRecords' => function (HasMany $q) use ($actor) {
                    $q->where('user_id', $actor->id)
                        ->orderByDesc('cooked_at')
                        ->limit(1);
                },
            ]);
    }
}
