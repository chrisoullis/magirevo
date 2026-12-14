<?php

namespace App\Policies;

use App\Models\RecipeRatingReply;
use App\Models\User;

class RecipeRatingReplyPolicy
{
    public function create(User $user): bool
    {
        return $user->hasVerifiedEmail();
    }

    public function update(User $user, RecipeRatingReply $reply): bool
    {
        return $user->id === $reply->user_id;
    }

    public function delete(User $user, RecipeRatingReply $reply): bool
    {
        return $user->id === $reply->user_id;
    }
}
