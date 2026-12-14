@extends('layouts.app')

@section('title', $heading.' | My Kitchen')
@section('robots', 'noindex, nofollow')
@section('private_page', '1')
@section('canonical', route('password.request', ['locale' => app()->getLocale()], false))

@section('content')
    <section class="auth-page auth-recovery" aria-labelledby="recovery-heading">
        <div class="auth-panel">
            <h1 id="recovery-heading">{{ $heading }}</h1>
            @yield('recovery-form')
            <p class="auth-switch">
                <a href="{{ route('login.localized', ['locale' => app()->getLocale()], false) }}">{{ __('passwords.back_to_login') }}</a>
            </p>
        </div>
    </section>
@endsection

@push('scripts')
    <script>
        (() => {
            const form = document.querySelector('[data-recovery-form]');
            const toggle = form.querySelector('[data-password-visibility]');
            const submit = form.querySelector('button[type="submit"]');
            const status = form.querySelector('[data-submit-status]');

            if (toggle) {
                toggle.closest('label').hidden = false;
                toggle.addEventListener('change', () => {
                    form.querySelectorAll('[autocomplete="new-password"]').forEach(input => {
                        input.type = toggle.checked ? 'text' : 'password';
                    });
                });
            }

            form.addEventListener('submit', () => {
                submit.disabled = true;
                status.textContent = status.dataset.submitStatus;
            });

            window.addEventListener('pageshow', () => {
                submit.disabled = false;
                status.textContent = '';
            });
        })();
    </script>
@endpush
