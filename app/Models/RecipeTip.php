<?php

namespace App\Models;

use Astrotomic\Translatable\Translatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class RecipeTip extends Model
{
    use Translatable;

    public array $translatedAttributes = ['heading', 'body'];

    protected $fillable = ['author_id', 'type', 'printable'];

    protected function casts(): array
    {
        return [
            'printable' => 'boolean',
            'published_at' => 'immutable_datetime',
        ];
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published')->where('published_at', '<=', now());
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function recipes(): BelongsToMany
    {
        return $this->belongsToMany(Recipe::class, 'recipe_tip_links')->withPivot(['sort_order', 'recipe_revision_id'])->orderByPivot('sort_order');
    }

    public function scopeWithCurrentPublicRecipe(Builder $query): Builder
    {
        return $query->whereHas('recipes', fn (Builder $recipes) => $recipes->published()
            ->whereRaw('recipe_tip_links.recipe_revision_id IS NOT DISTINCT FROM recipes.current_revision_id'));
    }

    public function articles(): BelongsToMany
    {
        return $this->belongsToMany(EditorialArticle::class, 'article_tip_links')->withPivot('sort_order')->orderByPivot('sort_order');
    }
}
