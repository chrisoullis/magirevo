@extends('layouts.app')

@section('private_page', '1')
@section('robots', 'noindex, nofollow')
@section('canonical', route('articles.index', ['locale' => $locale], false))
@section('title', __('newsletter.'.$purpose).' | My Kitchen')

@section('content')
    <section class="shell editorial-detail">
        <h1>{{ __('newsletter.'.$purpose) }}</h1>
        @if ($grant)
            <form method="post" action="{{ route('newsletter.'.$purpose.'.submit', compact('locale', 'token'), false) }}">
                @csrf
                <button class="button button-dark" type="submit">{{ __('newsletter.'.$purpose) }}</button>
            </form>
            @if ($purpose === 'unsubscribe' && $language)
                <form class="editorial-filters" method="post" action="{{ route('newsletter.preferences', compact('locale', 'token'), false) }}">
                    @csrf
                    <label>{{ __('newsletter.language') }}
                        <select name="language">
                            <option value="en" @selected($language === 'en')>English</option>
                            <option value="el" @selected($language === 'el')>Ελληνικά</option>
                        </select>
                    </label>
                    <button class="button" type="submit">{{ __('newsletter.save_preferences') }}</button>
                </form>
            @endif
        @else
            <p>{{ __('newsletter.invalid') }}</p>
        @endif
    </section>
@endsection
