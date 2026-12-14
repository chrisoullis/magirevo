@extends('layouts.app')

@section('title', ($copy->seo_title ?: $copy->title).' | My Kitchen')
@section('meta_description', $copy->seo_description ?: $copy->excerpt)
@section('canonical', $alternateUrls[$locale])
@section('og_type', 'article')
@if ($hero)
    @section('og_image', url($hero->publicUrl()))
@endif
@push('head')
    <script type="application/ld+json">{!! \Illuminate\Support\Js::encode($structuredData) !!}</script>
@endpush

@section('content')
    <article class="shell editorial-detail">
        <header>
            <a href="{{ route('articles.index', ['locale' => $locale], false) }}">{{ __('editorial.articles') }}</a>
            <h1>{{ $copy->title }}</h1>
            <p class="editorial-excerpt">{{ $copy->excerpt }}</p>
            <p>
                @if ($article->author){{ $article->author->name }} · @endif
                <time datetime="{{ $article->published_at->toDateString() }}">{{ $article->published_at->locale($locale)->isoFormat('LL') }}</time>
                @if ($article->updated_at->toDateString() > $article->published_at->toDateString())
                    · {{ __('editorial.updated') }} <time datetime="{{ $article->updated_at->toDateString() }}">{{ $article->updated_at->locale($locale)->isoFormat('LL') }}</time>
                @endif
            </p>
        </header>
        @if ($hero)
            <figure>
                <img src="{{ $hero->publicUrl() }}" alt="{{ $copy->hero_alt }}" @if($hero->width && $hero->height) width="{{ $hero->width }}" height="{{ $hero->height }}" @endif>
                @if ($copy->hero_caption)<figcaption>{{ $copy->hero_caption }}</figcaption>@endif
            </figure>
        @endif
        @if ($blocks->whereNotNull('heading')->count() > 1)
            <nav aria-label="{{ __('editorial.contents') }}">
                <h2>{{ __('editorial.contents') }}</h2>
                <ul>
                    @foreach ($blocks->whereNotNull('heading') as $block)
                        <li><a href="#{{ $block['heading'] }}">{{ $block['text'] }}</a></li>
                    @endforeach
                </ul>
            </nav>
        @endif
        <div class="editorial-copy">
            @foreach ($blocks as $block)
                @if ($block['heading'])
                    <h2 id="{{ $block['heading'] }}">{{ $block['text'] }}</h2>
                @else
                    <p>{{ $block['text'] }}</p>
                @endif
            @endforeach
        </div>
        @foreach (['recipes' => $recipes, 'ingredients' => $ingredients, 'related' => $related] as $kind => $entries)
            @if ($entries->isNotEmpty())
                <section aria-labelledby="editorial-{{ $kind }}">
                    <h2 id="editorial-{{ $kind }}">{{ __('editorial.'.$kind) }}</h2>
                    <ul>
                        @foreach ($entries as $entry)
                            @php($localized = $entry->translate($locale, false))
                            @if ($localized?->slug)
                                <li><a @if($kind === 'recipes' && config('analytics.enabled') && config('analytics.product_enabled')) data-editorial-analytics="{{ route('analytics.editorial.article', ['locale' => $locale, 'article' => $article->id, 'kind' => 'recipe', 'item' => $entry->id], false) }}" @endif href="{{ route(match($kind) {'recipes' => 'recipes.show', 'ingredients' => 'ingredients.show', default => 'articles.show'}, ['locale' => $locale, 'slug' => $localized->slug], false) }}">{{ $localized->title ?? $localized->name }}</a></li>
                            @endif
                        @endforeach
                    </ul>
                </section>
            @endif
        @endforeach
        @if ($tips->isNotEmpty())
            <section aria-labelledby="editorial-tips">
                <h2 id="editorial-tips">{{ __('editorial.tips') }}</h2>
                @foreach ($tips as $tip)
                    @php($tipCopy = $tip->translate($locale, false))
                    @if ($tipCopy)
                        <details @if(config('analytics.enabled') && config('analytics.product_enabled')) data-editorial-analytics="{{ route('analytics.editorial.article', ['locale' => $locale, 'article' => $article->id, 'kind' => 'tip', 'item' => $tip->id], false) }}" @endif><summary>{{ $tipCopy->heading }}</summary><p>{{ $tipCopy->body }}</p></details>
                    @endif
                @endforeach
            </section>
        @endif
    </article>
@endsection
