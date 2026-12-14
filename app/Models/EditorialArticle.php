<?php

namespace App\Models;

use Astrotomic\Translatable\Translatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EditorialArticle extends Model
{
    use Translatable;

    public array $translatedAttributes = ['title', 'slug', 'excerpt', 'body', 'seo_title', 'seo_description', 'hero_alt', 'hero_caption'];

    protected $fillable = ['author_id', 'category_id', 'hero_media_id', 'featured', 'publish_at'];

    protected function casts(): array
    {
        return [
            'featured' => 'boolean',
            'publish_at' => 'immutable_datetime',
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

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function heroMedia(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    public function recipes(): BelongsToMany
    {
        return $this->belongsToMany(Recipe::class, 'article_recipe_links')->withPivot('sort_order')->orderByPivot('sort_order');
    }

    public function ingredients(): BelongsToMany
    {
        return $this->belongsToMany(Ingredient::class, 'article_ingredient_links')->withPivot('sort_order')->orderByPivot('sort_order');
    }

    public function tips(): BelongsToMany
    {
        return $this->belongsToMany(RecipeTip::class, 'article_tip_links')->withPivot('sort_order')->orderByPivot('sort_order');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(EditorialArticleVersion::class);
    }
}
