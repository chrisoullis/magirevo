<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CookingRecordPhoto extends Model
{
    protected $table = 'cooking_record_photos';

    protected $fillable = [
        'is_published',
        'moderation_status',
        'moderation_reason',
    ];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function cookingRecord(): BelongsTo
    {
        return $this->belongsTo(RecipeCookingRecord::class);
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    public function scopePrivate(Builder $query): Builder
    {
        return $query->where('is_published', false);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('moderation_status', 'approved');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('moderation_status', 'pending');
    }

    public function isPublished(): bool
    {
        return $this->is_published;
    }

    public function isApproved(): bool
    {
        return $this->moderation_status === 'approved';
    }

    public function isPending(): bool
    {
        return $this->moderation_status === 'pending';
    }

    public function isRejected(): bool
    {
        return $this->moderation_status === 'rejected';
    }
}
