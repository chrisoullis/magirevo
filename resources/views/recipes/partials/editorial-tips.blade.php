@if ($editorialTips->isNotEmpty())
    <section class="editorial-tips" aria-labelledby="editorial-tips-title">
        <h2 id="editorial-tips-title">{{ __('editorial.tips') }}</h2>
        @foreach ($editorialTips as $tip)
            @php($copy = $tip->translate($locale, false))
            @if ($printing)
                <h3>{{ $copy->heading }}</h3>
                <p>{{ $copy->body }}</p>
            @else
                <details @if(config('analytics.enabled') && config('analytics.product_enabled')) data-editorial-analytics="{{ route('analytics.editorial.tip', ['locale' => $locale, 'recipe' => $recipe->id, 'tip' => $tip->id], false) }}" @endif>
                    <summary><span>{{ __('editorial.types.'.$tip->type) }}</span> {{ $copy->heading }}</summary>
                    <p>{{ $copy->body }}</p>
                    @if (\Illuminate\Support\Facades\Route::has('articles.show'))
                        @foreach ($tip->articles as $article)
                            @php($articleCopy = $article->translate($locale, false))
                            @if ($articleCopy?->slug)
                                <p><a href="{{ route('articles.show', ['locale' => $locale, 'slug' => $articleCopy->slug], false) }}">{{ $articleCopy->title }}</a></p>
                            @endif
                        @endforeach
                    @endif
                </details>
            @endif
        @endforeach
    </section>
@endif
