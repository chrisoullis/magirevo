<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecipeCookingRecord extends Model
{
    protected $fillable = [
        'user_id',
        'recipe_id',
        'recipe_revision_id',
        'cooking_session_id',
        'cooked_at',
        'personal_result_rating',
        'private_note',
        'servings_prepared',
    ];

    protected function casts(): array
    {
        return [
            'cooked_at' => 'datetime',
            'personal_result_rating' => 'integer',
            'servings_prepared' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class)->withTrashed();
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(RecipeRevision::class, 'recipe_revision_id');
    }

    public function cookingSession(): BelongsTo
    {
        return $this->belongsTo(CookingSession::class, 'cooking_session_id', 'id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(CookingRecordPhoto::class);
    }

    public function publicPhotos(): HasMany
    {
        return $this->photos()->published()->approved();
    }

    public function publicReview(): BelongsTo
    {
        return $this->belongsTo(RecipeRating::class, 'id', 'cooking_record_id');
    }
}
