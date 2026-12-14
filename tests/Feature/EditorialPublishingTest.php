<?php

namespace Tests\Feature;

use App\Filament\Resources\Editorial\Pages\ListEditorialArticles;
use App\Models\EditorialArticle;
use App\Models\Recipe;
use App\Models\RecipeTip;
use App\Models\User;
use App\Services\AnalyticsReportService;
use App\Services\EditorialPublishingService;
use App\Services\RecipeRevisionService;
use App\Support\AppPermissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EditorialPublishingTest extends TestCase
{
    use RefreshDatabase;

    public function test_bilingual_review_creates_a_version_and_preview_is_private_and_escaped(): void
    {
        $service = app(EditorialPublishingService::class);
        $author = $this->staff();
        $reviewer = $this->staff();
        $draft = $service->save($author, new EditorialArticle, ['copy' => ['en' => $this->copy('fresh-cooking')]]);

        $url = URL::temporarySignedRoute('editorial.preview', now()->addMinutes(15), ['locale' => 'en', 'kind' => 'article', 'id' => $draft->id]);
        $this->get($url)->assertRedirect();
        $this->actingAs($author)->get($url)->assertOk()->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', false);
        $service->transition($author, $draft, 'review');

        try {
            $service->transition($reviewer, $draft, 'published');
            $this->fail('An untranslated draft was published.');
        } catch (ValidationException) {
            $this->assertSame('review', $draft->fresh()->status);
        }

        $service->transition($reviewer, $draft, 'draft');
        $draft->refresh();
        $draft = $service->save($author, $draft, ['copy' => ['en' => $this->copy('fresh-cooking'), 'el' => $this->copy('μαγειρική')]], $draft->edit_version);
        $service->transition($author, $draft, 'review');

        try {
            $service->transition($author, $draft, 'published');
            $this->fail('The author was allowed to self-approve.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $service->transition($reviewer, $draft, 'published');
        $this->assertSame('published', $draft->fresh()->status);
        $this->assertSame('μαγειρική', $draft->versions()->sole()->snapshot['copy']['el']['slug']);
    }

    public function test_private_recipes_cannot_be_attached_and_contributors_cannot_enter_editorial_admin(): void
    {
        $this->actingAs(User::factory()->contributor()->create())->get('/admin/editorial/recipe-tips')->assertForbidden();
        $recipe = Recipe::factory()->create();
        $author = $this->staff();
        $this->actingAs($author)->get('/admin/editorial/recipe-tips')->assertOk();

        $this->expectException(ValidationException::class);
        app(EditorialPublishingService::class)->save($author, new RecipeTip, [
            'type' => 'storage',
            'recipes' => [$recipe->id],
            'copy' => ['en' => ['heading' => 'Storage']],
        ]);
    }

    public function test_published_tips_are_localized_printable_and_hidden_when_archived(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $author = $this->staff();
        $reviewer = $this->staff();
        $service = app(EditorialPublishingService::class);
        $tip = $service->save($author, new RecipeTip, [
            'type' => 'storage',
            'printable' => true,
            'recipes' => [$recipe->id],
            'copy' => ['en' => ['heading' => 'Store airtight', 'body' => 'Use a sealed container.'], 'el' => ['heading' => 'Αεροστεγές δοχείο', 'body' => 'Χρησιμοποιήστε κλειστό δοχείο.']],
        ]);
        $path = '/el/recipes/'.$recipe->translate('el', false)->slug;
        $this->get($path)->assertOk()->assertDontSee('Αεροστεγές δοχείο');
        $service->transition($author, $tip, 'review');
        $service->transition($reviewer, $tip, 'published');
        config(['analytics.enabled' => true, 'analytics.product_enabled' => true]);
        $reviewer->givePermissionTo(Permission::findOrCreate(AppPermissions::ANALYTICS_VIEW, 'web'));
        $this->withSession(['analytics_consent' => true])->get($path)->assertOk()->assertSee('Αεροστεγές δοχείο')->assertDontSee('Store airtight');
        $this->post("/el/analytics/editorial/recipes/{$recipe->id}/tips/{$tip->id}")->assertNoContent();
        $date = now('UTC')->toDateString();
        $report = app(AnalyticsReportService::class)->report($reviewer, $date, $date);
        $this->assertSame($path.'#editorial-tips-title', $report['editorial'][0]['url']);
        $this->get($path.'/print')->assertOk()->assertSee('Αεροστεγές δοχείο');
        $service->transition($reviewer, $tip, 'archived');
        $this->get($path)->assertOk()->assertDontSee('Αεροστεγές δοχείο');
    }

    public function test_scheduled_articles_appear_in_both_languages_and_filter_withdrawn_recipes(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $recipeLink = route('recipes.show', ['locale' => 'en', 'slug' => $recipe->translate('en', false)->slug], false);
        $service = app(EditorialPublishingService::class);
        $author = $this->staff();
        $reviewer = $this->staff();
        $article = $service->save($author, new EditorialArticle, [
            'publish_at' => now()->addHour()->toDateTimeString(),
            'recipes' => [$recipe->id],
            'copy' => ['en' => $this->copy('fresh-cooking'), 'el' => $this->copy('μαγειρική')],
        ]);
        $service->transition($author, $article, 'review');
        $service->transition($reviewer, $article, 'published');

        $this->get('/en/articles/fresh-cooking')->assertNotFound();
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('/en/articles/fresh-cooking');
        $this->travel(2)->hours();
        $this->get('/en/articles?q=fresh')->assertOk()->assertSee('Fresh cooking');
        $this->get('/en/articles/fresh-cooking')->assertOk()->assertSee($recipeLink)->assertSee('application/ld+json');
        $this->get(route('articles.show', ['locale' => 'el', 'slug' => 'μαγειρική']))->assertOk()->assertSee('/en/articles/fresh-cooking');
        $this->get('/sitemap.xml')->assertOk()->assertSee('/en/articles/fresh-cooking');
        $recipe->delete();
        $this->get('/en/articles/fresh-cooking')->assertOk()->assertDontSee($recipeLink);
    }

    public function test_editorial_analytics_observes_consent_and_hides_archived_subjects(): void
    {
        config(['analytics.enabled' => true, 'analytics.product_enabled' => true]);
        $service = app(EditorialPublishingService::class);
        $recipe = Recipe::factory()->published()->create();
        $author = $this->staff();
        $reviewer = $this->staff();
        $reviewer->givePermissionTo(Permission::findOrCreate(AppPermissions::ANALYTICS_VIEW, 'web'));
        $article = $service->save($author, new EditorialArticle, [
            'recipes' => [$recipe->id],
            'copy' => ['en' => $this->copy('fresh-cooking'), 'el' => $this->copy('μαγειρική')],
        ]);
        $service->transition($author, $article, 'review');
        $service->transition($reviewer, $article, 'published');

        $this->get('/en/articles/fresh-cooking')->assertOk();
        $this->assertDatabaseCount('analytics_events', 0);
        $this->withSession(['analytics_consent' => true])->get('/en/articles/fresh-cooking')->assertOk();
        $this->post("/en/analytics/editorial/articles/{$article->id}/recipe/{$recipe->id}")->assertNoContent();
        $this->assertDatabaseHas('analytics_events', ['metric_code' => 'article_view', 'subject_type' => 'article', 'subject_id' => $article->id]);
        $this->assertDatabaseHas('analytics_events', ['metric_code' => 'article_recipe_click', 'subject_id' => $article->id, 'locale' => 'en']);
        $reporting = app(AnalyticsReportService::class);
        $date = now('UTC')->toDateString();
        $this->assertCount(2, $reporting->report($reviewer, $date, $date)['editorial']);
        $service->transition($reviewer, $article, 'archived');
        $this->assertSame([], $reporting->report($reviewer, $date, $date)['editorial']);
    }

    public function test_filament_creates_drafts_and_rejects_slug_collisions(): void
    {
        $author = $this->staff();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        $data = ['copy' => ['en' => $this->copy('fresh-cooking')]];

        Livewire::test(ListEditorialArticles::class)
            ->callAction(TestAction::make('newDraft')->table(), $data)
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('editorial_article_translations', ['locale' => 'en', 'slug' => 'fresh-cooking']);

        $this->expectException(ValidationException::class);
        app(EditorialPublishingService::class)->save($author, new EditorialArticle, $data);
    }

    public function test_a_tip_is_hidden_after_a_new_recipe_revision(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $author = $this->staff();
        $reviewer = $this->staff();
        $service = app(EditorialPublishingService::class);
        $tip = $service->save($author, new RecipeTip, [
            'type' => 'technique', 'recipes' => [$recipe->id],
            'copy' => ['en' => ['heading' => 'Rest the dough', 'body' => 'Let the dough rest.'], 'el' => ['heading' => 'Ξεκούραση ζύμης', 'body' => 'Αφήστε τη ζύμη να ξεκουραστεί.']],
        ]);
        $service->transition($author, $tip, 'review');
        $service->transition($reviewer, $tip, 'published');

        $url = route('recipes.show', ['locale' => 'en', 'slug' => $recipe->translate('en', false)->slug]);
        $this->get($url)->assertOk()->assertSee('Rest the dough');
        app(RecipeRevisionService::class)->syncPublishedFromLive($recipe->id, $reviewer->id);
        $this->get($url)->assertOk()->assertDontSee('Rest the dough');
    }

    private function staff(): User
    {
        $user = User::factory()->admin()->create();
        foreach ([AppPermissions::EDITORIAL_EDIT, AppPermissions::EDITORIAL_REVIEW] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function copy(string $slug): array
    {
        return ['title' => 'Fresh cooking', 'slug' => $slug, 'excerpt' => 'Simple advice', 'body' => '<script>alert(1)</script>'];
    }
}
