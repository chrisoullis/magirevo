<?php

namespace App\Http\Controllers;

use App\Services\MealPlanShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

class MealPlanShareController extends Controller
{
    public function show(Request $request): Response
    {
        $locale = $request->query('locale');
        if (in_array($locale, config('translatable.locales'), true)) {
            App::setLocale($locale);
        }

        return response()->view('sharing.week')
            ->withHeaders([
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive',
                'Referrer-Policy' => 'no-referrer',
            ]);
    }

    public function content(Request $request, MealPlanShareService $shares): JsonResponse
    {
        $token = substr((string) $request->header('Authorization'), 7);
        abort_unless(str_starts_with((string) $request->header('Authorization'), 'Bearer ') && preg_match('/^[A-Za-z0-9]{64}$/', $token), 404);
        $share = $shares->redeem($token);
        abort_if($share === null, 404);
        app()->setLocale($share->locale);

        return response()->json([
            'locale' => $share->locale,
            'page_title' => __('sharing.week.title'),
            'heading' => __('sharing.week.heading'),
            'copy_warning' => __('sharing.week.copy_warning'),
            'expiry_message' => __('sharing.week.expiry_js'),
            'print_label' => __('sharing.week.print'),
            'meal_labels' => collect(['breakfast', 'lunch', 'dinner', 'snack'])->mapWithKeys(fn ($meal) => [$meal => __('planner.meals.'.$meal)]),
            'servings_label' => __('site.servings'),
            'expires_at' => $share->expires_at->timezone($share->timezone)->translatedFormat('j F Y H:i'),
            'snapshot' => $share->snapshot_payload,
        ])->withHeaders([
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
