@extends('layouts.app')
@section('title', __('analytics.preferences'))
@section('content')
<section class="section shell">
    <h1>{{ __('analytics.preferences') }}</h1>
    <p>{{ __('analytics.consent_notice') }}</p>
    <p>{{ session('analytics_consent') === true ? __('analytics.allowed') : __('analytics.refused') }}</p>
    <form method="POST" action="{{ route('analytics.preferences.update', ['locale' => app()->getLocale()]) }}">
        @csrf
        <button class="button" name="consent" value="allow">{{ __('analytics.allow') }}</button>
        <button class="button" name="consent" value="refuse">{{ __('analytics.refuse') }}</button>
    </form>
</section>
@endsection
