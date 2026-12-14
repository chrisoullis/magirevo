<?php

namespace App\Http\Controllers;

use App\Models\RecipeRating;
use App\Models\RecipeRatingReply;
use App\Services\RecipeRatingReplyService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class RecipeRatingReplyController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private RecipeRatingReplyService $service) {}

    public function store(Request $request, RecipeRating $rating)
    {
        Gate::authorize('create', RecipeRatingReply::class);

        $validated = $request->validate([
            'reply_text' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $reply = $this->service->create(
            auth()->user(),
            $rating,
            $validated['reply_text']
        );

        return back()->with('success', __('cooking.reply_posted_success'));
    }

    public function update(Request $request, RecipeRatingReply $reply)
    {
        $this->authorize('update', $reply);

        $validated = $request->validate([
            'reply_text' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $this->service->update(
            auth()->user(),
            $reply,
            $validated['reply_text']
        );

        return back()->with('success', __('cooking.reply_updated_success'));
    }

    public function destroy(RecipeRatingReply $reply)
    {
        $this->authorize('delete', $reply);

        $this->service->delete(auth()->user(), $reply);

        return back()->with('success', __('cooking.reply_deleted_success'));
    }
}
