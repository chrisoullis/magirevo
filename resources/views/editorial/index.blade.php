@extends('layouts.app')

@section('title', __('editorial.articles').' | My Kitchen')
@section('meta_description', __('editorial.description'))
@section('canonical', $alternateUrls[$locale])

@section('content')
    <section class="shell editorial-hub">
        <h1>{{ __('editorial.articles') }}</h1>
        <p>{{ __('editorial.description') }}</p>
        <form class="editorial-filters" method="get" action="{{ route('articles.index', ['locale' => $locale], false) }}">
            <label>{{ __('editorial.search') }}<input type="search" name="q" value="{{ $search }}" maxlength="100"></label>
            @if ($topics->isNotEmpty())
                <label>{{ __('editorial.topic') }}
                    <select name="topic">
                        <option value="">{{ __('editorial.all_topics') }}</option>
                        @foreach ($topics as $category)
                            <option value="{{ $category->code }}" @selected($topic === $category->code)>{{ $category->translate($locale, false)?->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <button type="submit" class="button button-dark">{{ __('editorial.search') }}</button>
        </form>
        <div class="editorial-grid">
            @forelse ($articles as $article)
                @php($entry = $article->translate($locale, false))
                <article class="editorial-card @if($article->featured) editorial-card-featured @endif">
                    @if ($article->category?->translate($locale, false)?->name)
                        <p>{{ $article->category->translate($locale, false)->name }}</p>
                    @endif
                    <h2><a href="{{ route('articles.show', ['locale' => $locale, 'slug' => $entry->slug], false) }}">{{ $entry->title }}</a></h2>
                    <p>{{ $entry->excerpt }}</p>
                </article>
            @empty
                <p>{{ __('editorial.empty') }}</p>
            @endforelse
        </div>
        {{ $articles->links() }}
    </section>
@endsection
