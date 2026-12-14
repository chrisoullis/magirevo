@if (app(\App\Services\NewsletterConfiguration::class)->canAcquire())
    <section class="shell newsletter-signup" id="newsletter" aria-labelledby="newsletter-heading">
        <h2 id="newsletter-heading">{{ __('newsletter.title') }}</h2>
        <p>{{ __('newsletter.frequency') }}</p>
        <form class="auth-form" method="post" action="{{ route('newsletter.subscribe', ['locale' => app()->getLocale()], false) }}">
            @csrf
            <label for="newsletter-email">{{ __('newsletter.email') }}</label>
            <input id="newsletter-email" name="email" type="email" autocomplete="email" maxlength="255" required>
            @error('email', 'newsletter')<p role="alert" class="field-error">{{ $message }}</p>@enderror
            <div hidden><label>{{ __('newsletter.website') }}<input name="website" type="text" autocomplete="off" tabindex="-1"></label></div>
            <label class="remember-option"><input name="consent" type="checkbox" value="1" required><span>{{ __('newsletter.consent') }}</span></label>
            @error('consent', 'newsletter')<p role="alert" class="field-error">{{ $message }}</p>@enderror
            <p><a href="{{ config('newsletter.privacy_url') }}">{{ __('newsletter.privacy') }}</a></p>
            <button type="submit" class="button button-dark">{{ __('newsletter.subscribe') }}</button>
        </form>
    </section>
@endif
