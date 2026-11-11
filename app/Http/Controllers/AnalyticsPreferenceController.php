<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AnalyticsPreferenceController extends Controller
{
    public function show(): View
    {
        return view('analytics.preferences');
    }

    public function update(Request $request, string $locale): RedirectResponse
    {
        $data = $request->validate(['consent' => ['required', 'in:allow,refuse']]);
        $request->session()->put('analytics_consent', $data['consent'] === 'allow');

        return redirect()->route('analytics.preferences', ['locale' => $locale])->with('status', __('analytics.preferences_saved'));
    }
}
