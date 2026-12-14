@extends('auth.recovery', ['heading' => __('passwords.request_heading')])

@section('recovery-form')
    <p class="auth-intro">{{ __('passwords.request_intro') }}</p>
    <form class="auth-form" data-recovery-form method="post" action="{{ route('password.email', ['locale' => app()->getLocale()], false) }}">
        @csrf
        @include('auth.recovery-email')
        <button class="button button-dark auth-submit" type="submit">{{ __('passwords.send_button') }}</button>
        <span class="auth-progress" role="status" data-submit-status="{{ __('passwords.sending') }}"></span>
    </form>
@endsection
