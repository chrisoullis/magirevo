<?php

namespace App\Http\Controllers;

use App\Models\CookingSession;
use App\Services\AnalyticsActionToken;
use App\Services\AnalyticsTracker;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class CookingAnalyticsController extends Controller
{
    public function __invoke(Request $request, AnalyticsActionToken $tokens, AnalyticsTracker $tracker): Response
    {
        $data = $request->validate([
            'token' => ['nullable', 'string', 'max:4096'], 'session' => ['nullable', 'uuid'],
            'interaction' => ['required', 'uuid'],
            'action' => ['required', Rule::in(['started', 'resumed', 'completed', 'abandoned', 'progress', 'timer_used'])],
        ]);
        if (! $tracker->enabled('cooking_started') || ! $tracker->consented() || ! $tracker->humanRequest()) {
            return response()->noContent();
        }
        if ($request->user()?->hasVerifiedEmail() && config('cooking.sessions_enabled')) {
            abort_unless($data['action'] === 'abandoned' && isset($data['session']), 422);
            // Authorize without treating this explicit exit operation as a resume request.
            $session = CookingSession::query()->where('user_id', $request->user()->id)->findOrFail($data['session']);
            abort_unless($request->user()->can('view', $session), 404);
            if ($session->status !== 'completed') {
                $tracker->feature('cooking_abandoned', $data['interaction']);
            }
        } else {
            abort_unless(isset($data['token']) && $tokens->resolve($data['token']) !== null, 404);
            $flows = $request->session()->get('analytics_cooking', []);
            $flows = array_filter($flows, fn ($flow) => $flow['expires'] >= now()->timestamp);
            $key = hash('sha256', $data['interaction']);
            if (in_array($data['action'], ['started', 'resumed'], true)) {
                $flows = array_slice($flows, -19, preserve_keys: true);
                $flows[$key] ??= ['expires' => now()->addHours(2)->timestamp, 'completed' => false];
            } elseif (! isset($flows[$key]) || $flows[$key]['completed']) {
                return response()->noContent();
            }
            if ($data['action'] === 'completed' || $data['action'] === 'abandoned') {
                $flows[$key]['completed'] = true;
            }
            $request->session()->put('analytics_cooking', $flows);
            $tracker->feature('cooking_'.$data['action'], $data['interaction']);
        }

        return response()->noContent();
    }
}
