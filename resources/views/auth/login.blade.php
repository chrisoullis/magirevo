@extends('layouts.app')

@section('title', __('passwords.login_title').' | My Kitchen')
@section('meta_description', __('passwords.login_intro'))

@php
    $languageSwitchUrls = [
        'en' => route('login', [], false),
        'el' => route('login.localized', ['locale' => 'el'], false),
    ];
@endphp

@section('content')
    <section class="auth-page">
        <div class="auth-photo" role="img" aria-label="A table set for a shared meal"></div>
        <div class="auth-panel">
            <span class="eyebrow"><span class="eyebrow-dot"></span> {{ __('passwords.login_welcome') }}</span>
            <h1>{{ __('passwords.login_heading') }}<br><em>{{ __('passwords.login_heading_emphasis') }}</em></h1>
            <p class="auth-intro">{{ __('passwords.login_intro') }}</p>
            <form class="auth-form" method="post" action="{{ request()->routeIs('login.localized') ? route('login.localized', ['locale' => app()->getLocale()], false) : route('login', [], false) }}">
                @csrf
                <label for="email">{{ __('passwords.email') }}</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required autofocus>
                @error('email')<p class="field-error">{{ $message }}</p>@enderror
                <label for="password">{{ __('passwords.login_password') }}</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                @error('password')<p class="field-error">{{ $message }}</p>@enderror
                <a class="auth-recovery-link" href="{{ route('password.request', ['locale' => app()->getLocale()], false) }}">{{ __('passwords.forgot_link') }}</a>
                <label class="remember-option"><input type="checkbox" name="remember" value="1"><span>{{ __('passwords.login_remember') }}</span></label>
                <button class="button button-dark auth-submit" type="submit">{{ __('passwords.login_title') }} <span aria-hidden="true">&#8594;</span></button>
            </form>
            <p class="auth-switch">{{ __('passwords.login_new') }} <a href="{{ route('register', [], false) }}">{{ __('passwords.login_register') }}</a></p>
        </div>
    </section>
@endsection
