<?php

namespace App\Services;

use App\Models\EditorialArticle;
use App\Models\Ingredient;
use App\Models\Media;
use App\Models\Recipe;
use App\Models\RecipeTip;
use App\Models\User;
use App\Support\AppPermissions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EditorialPublishingService
{
    public const TIP_TYPES = ['preparation', 'storage', 'substitution', 'technique', 'troubleshooting', 'serving', 'make-ahead', 'freezing'];

    public function __construct(private AuditLogger $audit) {}

    public function save(User $actor, EditorialArticle|RecipeTip $content, array $data, ?int $version = null): EditorialArticle|RecipeTip
    {
        $this->authorize($actor, AppPermissions::EDITORIAL_EDIT);

        return DB::transaction(function () use ($actor, $content, $data, $version) {
            $article = $content instanceof EditorialArticle;
            $existing = $content->exists;
            if ($existing) {
                $content = $content->newQuery()->lockForUpdate()->findOrFail($content->id);
                $this->requireState($content, 'draft');
                abort_unless((int) $content->author_id === (int) $actor->id, 403);
                abort_unless((int) $content->edit_version === $version, 409);
            } else {
                $content->author_id = $actor->id;
            }

            $validated = Validator::make($data, [
                'recipes' => ['array', 'max:30'],
                'recipes.*' => ['integer', 'distinct'],
                'ingredients' => ['array', 'max:30'],
                'ingredients.*' => ['integer', 'distinct'],
                'tips' => ['array', 'max:30'],
                'tips.*' => ['integer', 'distinct'],
                'category_id' => ['nullable', 'exists:categories,id'],
                'hero_media_id' => ['nullable', 'integer'],
                'publish_at' => ['nullable', 'date'],
                'featured' => ['boolean'],
                'printable' => ['boolean'],
                'type' => [$article ? 'nullable' : 'required', Rule::in(self::TIP_TYPES)],
                'copy' => ['required', 'array:en,el'],
            ])->validate();

            $attributes = Arr::only($validated, $article ? ['category_id', 'hero_media_id', 'publish_at', 'featured'] : ['type', 'printable']);
            if ($article && ! empty($attributes['hero_media_id']) && ! $this->publicHero((int) $attributes['hero_media_id'])) {
                throw ValidationException::withMessages(['hero_media_id' => __('editorial.invalid_media')]);
            }

            $content->fill($attributes);
            $content->edit_version = $existing ? $content->edit_version + 1 : 1;
            $content->save();

            foreach ($validated['copy'] as $locale => $copy) {
                $rules = [];
                foreach ($content->translatedAttributes as $field) {
                    $rules[$field] = ['nullable', 'string', $field === 'body' ? ($article ? 'max:40000' : 'max:1800') : ($field === 'excerpt' ? 'max:1500' : 'max:255')];
                }
                if ($article) {
                    $rules['slug'][] = 'regex:/\A[\pL\pN]+(?:-[\pL\pN]+)*\z/u';
                    $rules['slug'][] = Rule::unique('editorial_article_translations', 'slug')
                        ->where('locale', $locale)->ignore($content->id, 'editorial_article_id');
                }
                $translation = Validator::make((array) $copy, $rules)->validate();
                $heading = $article ? 'title' : 'heading';
                $translation[$heading] ??= '';
                $content->translateOrNew($locale)->fill($translation);
            }
            $content->save();

            $recipeIds = $validated['recipes'] ?? [];
            $publicRecipes = Recipe::published()->whereKey($recipeIds)->pluck('current_revision_id', 'recipes.id');
            if ($publicRecipes->count() !== count($recipeIds)) {
                throw ValidationException::withMessages(['recipes' => __('editorial.invalid_recipes')]);
            }
            $positions = $this->positions($recipeIds);
            if (! $article) {
                foreach ($positions as $id => &$position) {
                    $position['recipe_revision_id'] = $publicRecipes[$id];
                }
                unset($position);
            }
            $content->recipes()->sync($positions);

            if ($article) {
                $ingredientIds = $validated['ingredients'] ?? [];
                $tipIds = $validated['tips'] ?? [];
                if (Ingredient::publiclyVisible('en')->publiclyVisible('el')->whereKey($ingredientIds)->count() !== count($ingredientIds)
                    || RecipeTip::query()->where('status', 'published')->whereKey($tipIds)->count() !== count($tipIds)) {
                    throw ValidationException::withMessages(['ingredients' => __('editorial.invalid_related')]);
                }
                $content->ingredients()->sync($this->positions($ingredientIds));
                $content->tips()->sync($this->positions($tipIds));
            }

            return $content;
        });
    }

    public function transition(User $actor, EditorialArticle|RecipeTip $content, string $next): void
    {
        $this->authorize($actor, $next === 'review' ? AppPermissions::EDITORIAL_EDIT : AppPermissions::EDITORIAL_REVIEW);

        DB::transaction(function () use ($actor, $content, $next): void {
            $content = $content->newQuery()->lockForUpdate()->findOrFail($content->id);
            $article = $content instanceof EditorialArticle;

            $this->requireState($content, match ($next) {
                'review' => 'draft',
                'published' => 'review',
                'archived' => 'published',
                'draft' => ['review', 'archived'],
                default => abort(422),
            });

            if ($next === 'review') {
                abort_unless((int) $content->author_id === (int) $actor->id, 403);
            }

            if ($next === 'published') {
                abort_if((int) $content->author_id === (int) $actor->id, 403);
                $this->validatePublication($content);
                $content->published_at = $article && $content->publish_at?->isFuture() ? $content->publish_at : now();
                if ($article) {
                    $content->versions()->create([
                        'approved_by' => $actor->id,
                        'edit_version' => $content->edit_version,
                        'snapshot' => [
                            'copy' => $content->translations->keyBy('locale')->map(fn ($item) => Arr::only($item->getAttributes(), $content->translatedAttributes))->all(),
                            'recipes' => $content->recipes()->pluck('recipes.id')->all(),
                            'ingredients' => $content->ingredients()->pluck('ingredients.id')->all(),
                            'tips' => $content->tips()->pluck('recipe_tips.id')->all(),
                            'hero_media_id' => $content->hero_media_id,
                        ],
                        'created_at' => now(),
                    ]);
                } else {
                    $content->approved_by = $actor->id;
                }
            }

            if ($next === 'draft') {
                $content->edit_version++;
            }

            $content->status = $next;
            $content->save();
            $this->audit->record('editorial.'.$next, ['content_type' => $article ? 'article' : 'tip', 'content_id' => $content->id]);
        });
    }

    public function publicHero(int $id): ?Media
    {
        return Media::query()->whereKey($id)->where('media_type', Media::TYPE_IMAGE)
            ->where('disk', 'public')->where('source', Media::SOURCE_LOCAL)
            ->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp', 'image/avif'])
            ->whereHas('categories')->first();
    }

    private function validatePublication(EditorialArticle|RecipeTip $content): void
    {
        $article = $content instanceof EditorialArticle;
        foreach (config('translatable.locales') as $locale) {
            $translation = $content->translate($locale, false);
            foreach ($article ? ['title', 'slug', 'excerpt', 'body'] : ['heading', 'body'] as $field) {
                if (trim((string) $translation?->{$field}) === '') {
                    throw ValidationException::withMessages(['copy.'.$locale.'.'.$field => __('editorial.incomplete_translation')]);
                }
            }
            if ($article && $content->hero_media_id && blank($translation->hero_alt)) {
                throw ValidationException::withMessages(['copy.'.$locale.'.hero_alt' => __('editorial.incomplete_translation')]);
            }
        }

        $links = $content->recipes();
        if (! $article) {
            $links->whereRaw('recipe_tip_links.recipe_revision_id IS NOT DISTINCT FROM recipes.current_revision_id');
        }
        $ids = $links->pluck('recipes.id');
        if (! $article && $ids->count() !== $content->recipes()->count()) {
            throw ValidationException::withMessages(['recipes' => __('editorial.invalid_recipes')]);
        }
        if ((! $article && $ids->isEmpty()) || Recipe::published()->whereKey($ids->all())->count() !== $ids->count()) {
            throw ValidationException::withMessages(['recipes' => __('editorial.invalid_recipes')]);
        }

        if ($article && $content->hero_media_id && ! $this->publicHero($content->hero_media_id)) {
            throw ValidationException::withMessages(['hero_media_id' => __('editorial.invalid_media')]);
        }
    }

    private function authorize(User $actor, string $permission): void
    {
        abort_unless($actor->isStaff() && $actor->can($permission), 403);
    }

    private function requireState(EditorialArticle|RecipeTip $content, array|string $states): void
    {
        abort_unless(in_array($content->status, (array) $states, true), 409);
    }

    private function positions(array $ids): array
    {
        return collect(array_values($ids))->mapWithKeys(fn (int $id, int $position) => [$id => ['sort_order' => $position]])->all();
    }
}
