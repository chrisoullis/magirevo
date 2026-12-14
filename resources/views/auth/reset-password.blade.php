@extends('auth.recovery', ['heading' => __('passwords.reset_heading')])

@section('recovery-form')
    <form class="auth-form" data-recovery-form method="post" action="{{ route('password.update', ['locale' => app()->getLocale()], false) }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        @include('auth.recovery-email')
        <label for="password">{{ __('passwords.new_password') }}</label>
        <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required
            aria-describedby="password-hint{{ $errors->has('password') ? ' password-error' : '' }}" @error('password') aria-invalid="true" @enderror>
        <p id="password-hint" class="auth-hint">{{ __('passwords.password_hint') }}</p>
        @error('password')<p id="password-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        <label for="password_confirmation">{{ __('passwords.confirm_password') }}</label>
        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" required>
        <label class="remember-option" hidden><input type="checkbox" data-password-visibility><span>{{ __('passwords.show_password') }}</span></label>
        <button class="button button-dark auth-submit" type="submit">{{ __('passwords.reset_button') }}</button>
        <span class="auth-progress" role="status" data-submit-status="{{ __('passwords.saving') }}"></span>
    </form>
    <p class="auth-switch"><a href="{{ route('password.request', ['locale' => app()->getLocale()], false) }}">{{ __('passwords.forgot_link') }}</a></p>
@endsection
