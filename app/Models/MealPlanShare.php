<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MealPlanShare extends Model
{
    protected $fillable = ['meal_plan_id', 'created_by', 'week_start', 'locale', 'timezone', 'snapshot_payload', 'schema_version', 'token_hash', 'expires_at', 'revoked_at', 'last_accessed_at', 'access_count'];

    protected function casts(): array
    {
        return ['week_start' => 'immutable_date', 'snapshot_payload' => 'array', 'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_accessed_at' => 'datetime', 'access_count' => 'integer'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MealPlan::class, 'meal_plan_id');
    }
}
