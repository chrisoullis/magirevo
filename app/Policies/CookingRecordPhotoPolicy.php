<?php

namespace App\Policies;

use App\Models\CookingRecordPhoto;
use App\Models\User;

class CookingRecordPhotoPolicy
{
    public function viewPublic(User $user): bool
    {
        return true;
    }

    public function viewPrivate(User $user, CookingRecordPhoto $photo): bool
    {
        return $user->id === $photo->cookingRecord->user_id;
    }

    public function create(User $user): bool
    {
        return $user->hasVerifiedEmail();
    }

    public function update(User $user, CookingRecordPhoto $photo): bool
    {
        return $user->id === $photo->cookingRecord->user_id;
    }

    public function delete(User $user, CookingRecordPhoto $photo): bool
    {
        return $user->id === $photo->cookingRecord->user_id;
    }

    public function publish(User $user, CookingRecordPhoto $photo): bool
    {
        return $user->id === $photo->cookingRecord->user_id;
    }
}
