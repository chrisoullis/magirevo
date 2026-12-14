<?php

namespace App\Policies;

use App\Models\RecipeCookingRecord;
use App\Models\User;

class RecipeCookingRecordPolicy
{
    /**
     * Only the owner can view their own cooking records (private).
     */
    public function view(User $user, RecipeCookingRecord $record): bool
    {
        return (int) $record->user_id === (int) $user->getKey();
    }

    /**
     * Any verified user can create a cooking record for a recipe they can access.
     */
    public function create(User $user, RecipeCookingRecord $record): bool
    {
        return $user->hasVerifiedEmail()
            && (int) $record->user_id === (int) $user->getKey();
    }

    /**
     * Only the owner can update their own cooking records.
     */
    public function update(User $user, RecipeCookingRecord $record): bool
    {
        return (int) $record->user_id === (int) $user->getKey();
    }

    /**
     * Only the owner can delete their own cooking records.
     */
    public function delete(User $user, RecipeCookingRecord $record): bool
    {
        return (int) $record->user_id === (int) $user->getKey();
    }
}
