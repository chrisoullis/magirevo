<?php

namespace App\Services;

use App\Models\Recipe;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class AnalyticsActionToken
{
    public function issue(Recipe $recipe): ?string
    {
        $tracker = app(AnalyticsTracker::class);
        if (! config('analytics.enabled') || ! $tracker->consented() || ! $recipe->isPubliclyAccessible()) {
            return null;
        }

        return Crypt::encryptString(json_encode(['recipe' => $recipe->id, 'revision' => $recipe->current_revision_id,
            'expires' => now()->addHours(2)->timestamp], JSON_THROW_ON_ERROR));
    }

    public function resolve(string $token): ?Recipe
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR);
            if ($data['expires'] < now()->timestamp) {
                return null;
            }
            $recipe = Recipe::query()->find($data['recipe']);

            return $recipe !== null && $recipe->isPubliclyAccessible() && $recipe->current_revision_id === $data['revision'] ? $recipe : null;
        } catch (Throwable) {
            return null;
        }
    }
}
