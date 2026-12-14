<?php

namespace App\Http\Controllers;

use App\Jobs\RequestNewsletterSubscription;
use App\Services\AnalyticsTracker;
use App\Services\NewsletterConfiguration;
use App\Services\NewsletterSubscriptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class NewsletterSubscriptionController
{
    public function subscribe(Request $request, string $locale, NewsletterConfiguration $configuration): RedirectResponse
    {
        abort_unless($configuration->canAcquire(), 404);

        $validator = Validator::make($request->only('email', 'consent', 'website'), [
            'email' => ['required', 'string', 'email', 'max:255'],
            'consent' => ['accepted'],
            'website' => ['nullable', 'string', 'max:255'],
        ], ['consent.accepted' => __('newsletter.consent_required')]);
        $destination = route('articles.index', ['locale' => $locale], false).'#newsletter';

        if ($validator->fails()) {
            return redirect()->to($destination)->withErrors($validator, 'newsletter');
        }

        if (blank($validator->validated()['website'] ?? null)) {
            try {
                RequestNewsletterSubscription::dispatch($validator->validated()['email'], $locale);
                app(AnalyticsTracker::class)->operational('newsletter_subscription_requested', 'email');
            } catch (Throwable) {
                report(new RuntimeException('Newsletter confirmation queue submission failed.'));
            }
        }

        return redirect()->to($destination)->with('status', __('newsletter.requested'));
    }

    public function confirmForm(string $locale, #[\SensitiveParameter] string $token, NewsletterSubscriptions $subscriptions): Response
    {
        return $this->form('confirm', $locale, $token, $subscriptions);
    }

    public function unsubscribeForm(string $locale, #[\SensitiveParameter] string $token, NewsletterSubscriptions $subscriptions): Response
    {
        return $this->form('unsubscribe', $locale, $token, $subscriptions);
    }

    public function confirm(string $locale, #[\SensitiveParameter] string $token, NewsletterSubscriptions $subscriptions): RedirectResponse
    {
        return $this->finish($locale, $subscriptions->confirm($token) ? 'confirmed' : 'invalid');
    }

    public function unsubscribe(string $locale, #[\SensitiveParameter] string $token, NewsletterSubscriptions $subscriptions): RedirectResponse
    {
        $subscriptions->unsubscribe($token);

        return $this->finish($locale, 'unsubscribed');
    }

    public function preferences(Request $request, string $locale, #[\SensitiveParameter] string $token, NewsletterSubscriptions $subscriptions): RedirectResponse
    {
        $language = $request->input('language');
        abort_unless(is_string($language) && in_array($language, config('translatable.locales'), true), 422);

        return $this->finish($locale, $subscriptions->preferences($token, $language) ? 'preferences_saved' : 'invalid');
    }

    private function form(string $purpose, string $locale, #[\SensitiveParameter] string $token, NewsletterSubscriptions $subscriptions): Response
    {
        $grant = $subscriptions->findToken($token, $purpose);
        $language = $grant && $purpose === 'unsubscribe' ? $grant->subscriber?->locale : null;

        return response()->view('newsletter.token', compact('purpose', 'locale', 'token', 'grant', 'language'), 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }

    private function finish(string $locale, string $status): RedirectResponse
    {
        return redirect()->to(route('articles.index', ['locale' => $locale], false))
            ->with('status', __('newsletter.'.$status))->header('Referrer-Policy', 'no-referrer');
    }
}
