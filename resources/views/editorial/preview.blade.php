@extends('layouts.app')

@section('private_page', '1')
@section('title', __('editorial.preview'))

@section('content')
    <article class="shell">
        <p>{{ __('editorial.preview') }}</p>
        <h1>{{ $translation?->title ?? $translation?->heading ?? __('editorial.untitled') }}</h1>
        @foreach (preg_split('/\R\s*\R/u', $translation?->body ?? '', -1, PREG_SPLIT_NO_EMPTY) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
    </article>
@endsection
