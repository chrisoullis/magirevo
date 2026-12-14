<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\EditorialArticle;
use App\Services\AnalyticsTracker;
use App\Services\EditorialPublishingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EditorialArticleController
{
    public function index(Request $request, string $locale): Response
    {
        $search = $request->input('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';
        $topic = $request->input('topic');
        $topic = is_string($topic) && strlen($topic) <= 150 ? $topic : '';

        $articles = EditorialArticle::published()->with(['translations', 'category.translations'])
            ->when($topic !== '', fn (Builder $query) => $query->whereHas('category', fn (Builder $category) => $category->where('code', $topic)))
            ->when($search !== '', fn (Builder $query) => $query->whereHas('translations', function (Builder $translation) use ($locale, $search): void {
                $pattern = '%'.addcslashes($search, '%_\\').'%';
                $translation->where('locale', $locale)->where(fn (Builder $copy) => $copy
                    ->where('title', 'ilike', $pattern)->orWhere('excerpt', 'ilike', $pattern));
            }))
            ->orderByDesc('featured')->orderByDesc('published_at')->orderByDesc('id')
            ->paginate(12)->appends(array_filter(['q' => $search, 'topic' => $topic]));

        $topics = Category::query()->whereIn('id', EditorialArticle::published()->select('category_id'))->with('translations')->orderBy('code')->get();

        return response()->view('editorial.index', [
            'articles' => $articles, 'topics' => $topics, 'locale' => $locale, 'search' => $search, 'topic' => $topic,
            'alternateUrls' => collect(config('translatable.locales'))->mapWithKeys(fn (string $language): array => [$language => route('articles.index', ['locale' => $language])])->all(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(string $locale, string $slug, EditorialPublishingService $publishing): Response
    {
        $article = EditorialArticle::published()->whereTranslation('slug', $slug, $locale)
            ->with(['translations', 'author', 'category.translations'])->firstOrFail();
        $copy = $article->translate($locale, false);
        app(AnalyticsTracker::class)->editorial('article_view', $article);
        $recipes = $article->recipes()->published()->with('translations')->get();
        $ingredients = $article->ingredients()->publiclyVisible($locale)->with('translations')->get();
        $tips = $article->tips()->published()->withCurrentPublicRecipe()->with('translations')->get();
        $related = EditorialArticle::published()->whereKeyNot($article->id)
            ->when($article->category_id, fn (Builder $query) => $query->where('category_id', $article->category_id))
            ->with('translations')->latest('published_at')->limit(3)->get();
        $hero = $article->hero_media_id ? $publishing->publicHero($article->hero_media_id) : null;
        $alternateUrls = $article->translations->mapWithKeys(fn ($translation): array => [
            $translation->locale => route('articles.show', ['locale' => $translation->locale, 'slug' => $translation->slug]),
        ])->all();

        $blocks = collect(preg_split('/\R\s*\R/u', $copy->body, -1, PREG_SPLIT_NO_EMPTY))
            ->values()->map(function (string $text, int $index): array {
                if (preg_match('/\A## ([^\r\n]+)\z/u', trim($text), $matches)) {
                    return ['heading' => 'section-'.($index + 1), 'text' => $matches[1]];
                }

                return ['heading' => null, 'text' => $text];
            });

        $structuredData = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'headline' => $copy->title,
            'description' => $copy->excerpt,
            'inLanguage' => $locale,
            'url' => $alternateUrls[$locale],
            'datePublished' => $article->published_at->toAtomString(),
            'dateModified' => $article->updated_at->toAtomString(),
            'author' => $article->author ? ['@type' => 'Person', 'name' => $article->author->name] : null,
            'image' => $hero ? url($hero->publicUrl()) : null,
        ]);

        return response()->view('editorial.show', compact(
            'article', 'copy', 'locale', 'recipes', 'ingredients', 'tips', 'related', 'hero', 'alternateUrls', 'structuredData', 'blocks',
        ))->header('Cache-Control', 'private, no-store');
    }
}
