<?php

namespace App\Http\Controllers;

use App\Services\AnalyticsActionToken;
use App\Services\AnalyticsTracker;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class RecipeShareAnalyticsController extends Controller
{
    public function __invoke(Request $request, AnalyticsActionToken $tokens, AnalyticsTracker $tracker): Response
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'], 'interaction' => ['required', 'uuid'],
            'action' => ['required', Rule::in(['opened', 'intent', 'copy', 'native_start', 'native_resolved', 'native_cancelled', 'search_click', 'cook_select', 'recommendation'])],
            'method' => ['required', Rule::in(['native', 'whatsapp', 'facebook', 'pinterest', 'email', 'copy_link', ''])],
        ]);
        $recipe = $tokens->resolve($data['token']);
        abort_if($recipe === null, 404);
        if (! $tracker->consented() || ! $tracker->humanRequest()) {
            return response()->noContent();
        }
        [$code, $method] = match ($data['action']) {
            'opened' => ['recipe_share_opened', ''],
            'intent' => ['recipe_share_intent', $data['method']],
            'copy' => ['recipe_share_copy_success', 'copy_link'],
            'native_start' => ['recipe_native_share_started', 'native'],
            'native_resolved' => ['recipe_native_share_resolved', 'native'],
            'native_cancelled' => ['recipe_native_share_cancelled', 'native'],
            'search_click' => ['search_result_clicked', ''],
            'cook_select' => ['cook_result_selected', ''],
            'recommendation' => ['recommendation_clicked', ''],
        };
        abort_if($data['action'] === 'intent' && ! in_array($method, ['whatsapp', 'facebook', 'pinterest', 'email'], true), 422);
        if (str_starts_with($data['action'], 'native_')) {
            $key = 'analytics_native.'.hash('sha256', $recipe->id.'|'.$data['interaction']);
            if ($data['action'] === 'native_start') {
                if (! $tracker->recipe($code, $recipe, $method, $data['interaction'])) {
                    return response()->noContent();
                }
                // Session state is bounded by the endpoint throttle and short expiry.
                $flows = $request->session()->get('analytics_native', []);
                $flows = array_slice(array_filter($flows, fn ($time) => $time >= now()->subMinutes(10)->timestamp), -19, preserve_keys: true);
                $request->session()->put('analytics_native', $flows);
                $request->session()->put($key, now()->timestamp);

                return response()->noContent();
            } else {
                $started = $request->session()->pull($key);
                if (! is_int($started) || $started < now()->subMinutes(10)->timestamp) {
                    return response()->noContent();
                }
            }
        }
        $tracker->recipe($code, $recipe, $method, $data['interaction']);

        return response()->noContent();
    }
}
