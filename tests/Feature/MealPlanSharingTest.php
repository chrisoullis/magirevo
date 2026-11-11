<?php

namespace Tests\Feature;

use App\Enums\HouseholdRole;
use App\Enums\MealType;
use App\Livewire\MealPlanner;
use App\Models\Household;
use App\Models\MealPlan;
use App\Models\MealPlanShare;
use App\Models\Recipe;
use App\Models\User;
use App\Notifications\MealPlanShareLink;
use App\Services\MealPlanService;
use App\Services\MealPlanShareService;
use App\Services\RecipeRevisionService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class MealPlanSharingTest extends TestCase
{
    use DatabaseTransactions;

    private function publicRecipe(User $author, string $title, string $slug): Recipe
    {
        $recipe = Recipe::factory()->published()->create(['author_id' => $author->id]);
        $recipe->fill(['en' => ['title' => $title, 'slug' => $slug, 'summary' => 'Public summary'], 'el' => ['title' => $title, 'slug' => $slug.'-el']])->save();
        app(RecipeRevisionService::class)->syncPublishedFromLive($recipe->id);

        return $recipe->fresh();
    }

    public function test_preview_redacts_private_names_and_excludes_notes_and_internal_ids(): void
    {
        $owner = User::factory()->contributor()->create();
        $plan = MealPlan::factory()->create(['created_by' => $owner->id]);
        $public = $this->publicRecipe($owner, 'Public stew', 'public-stew');
        $private = Recipe::factory()->create(['author_id' => $owner->id]);
        $private->fill(['en' => ['title' => 'Confidential supper', 'slug' => 'confidential-supper']])->save();
        foreach ([[$public, 'Public note'], [$private, 'Private note']] as [$recipe, $note]) {
            app(MealPlanService::class)->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 3, $note);
        }

        $preview = app(MealPlanShareService::class)->preview($owner, $plan, 'en');
        $json = json_encode($preview, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Public stew', $json);
        $this->assertStringContainsString(__('sharing.week.private_meal'), $json);
        $this->assertStringNotContainsString('Confidential supper', $json);
        $this->assertStringNotContainsString('Public note', $json);
        $this->assertStringNotContainsString('Private note', $json);
        $this->assertStringNotContainsString('recipe_id', $json);
    }

    public function test_snapshot_uses_only_token_hash_and_supports_expiry_redemption_and_revocation(): void
    {
        $owner = User::factory()->contributor()->create();
        $plan = MealPlan::factory()->create(['created_by' => $owner->id]);
        $recipe = $this->publicRecipe($owner, 'Shared stew', 'shared-stew');
        app(MealPlanService::class)->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 4);
        $service = app(MealPlanShareService::class);
        $preview = $service->preview($owner, $plan, 'en', true);
        $created = $service->create($owner, $plan, 'en', true, hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR)));

        $this->assertNotSame($created['token'], $created['share']->token_hash);
        $this->assertSame(hash('sha256', $created['token']), $created['share']->token_hash);
        $this->assertSame($created['share']->id, $service->redeem($created['token'])->id);
        try {
            DB::transaction(fn () => $created['share']->update(['snapshot_payload' => ['week_start' => '2000-01-01', 'days' => []]]));
            $this->fail('An immutable share snapshot was modified.');
        } catch (QueryException) {
            $this->assertSame('Shared stew', $service->redeem($created['token'])->snapshot_payload['days'][$plan->week_start->toDateString()][0]['name']);
        }
        $service->revoke($owner, $created['share']);
        $this->assertNull($service->redeem($created['token']));

        $previewWithoutServings = $service->preview($owner, $plan, 'en', false);
        $expired = $service->create($owner, $plan, 'en', false, hash('sha256', json_encode($previewWithoutServings, JSON_THROW_ON_ERROR)));
        Carbon::setTestNow(now()->addDays(8));
        $this->assertNull($service->redeem($expired['token']));
        Carbon::setTestNow();
    }

    public function test_deleting_source_plan_detaches_reference_without_changing_snapshot(): void
    {
        $owner = User::factory()->contributor()->create();
        $plan = MealPlan::factory()->create(['created_by' => $owner->id]);
        $recipe = $this->publicRecipe($owner, 'Saved roast', 'saved-roast');
        app(MealPlanService::class)->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 2);
        $shares = app(MealPlanShareService::class);
        $preview = $shares->preview($owner, $plan, 'en');
        $created = $shares->create($owner, $plan, 'en', false, hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR)));

        $plan->delete();

        $detached = $created['share']->fresh();
        $this->assertNull($detached->meal_plan_id);
        $this->assertEquals($preview, $detached->snapshot_payload);
        $this->assertSame($detached->id, $shares->redeem($created['token'])->id);
    }

    public function test_changed_preview_is_refused_and_non_editing_household_members_cannot_create_links(): void
    {
        $owner = User::factory()->contributor()->create();
        $viewer = User::factory()->contributor()->create();
        $household = Household::factory()->ownedBy($owner)->withMember($viewer, HouseholdRole::Viewer)->create();
        $plan = MealPlan::factory()->create(['household_id' => $household->id, 'created_by' => $owner->id]);
        $recipe = $this->publicRecipe($owner, 'Household stew', 'household-stew');
        app(MealPlanService::class)->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 2);
        $service = app(MealPlanShareService::class);
        $preview = $service->preview($owner, $plan, 'en');

        try {
            $service->create($owner, $plan, 'en', false, str_repeat('0', 64));
            $this->fail('A stale preview was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('share', $exception->errors());
        }

        $this->expectException(AuthorizationException::class);
        $service->preview($viewer, $plan, 'en');
    }

    public function test_email_delivery_is_queued_to_the_requested_address_and_keeps_token_out_of_audit_metadata(): void
    {
        Notification::fake();
        Log::spy();
        $owner = User::factory()->contributor()->create();
        $plan = MealPlan::factory()->create(['created_by' => $owner->id]);
        $recipe = $this->publicRecipe($owner, 'Email stew', 'email-stew');
        app(MealPlanService::class)->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 2);
        $shares = app(MealPlanShareService::class);
        $preview = $shares->preview($owner, $plan, 'el');
        $created = $shares->create($owner, $plan, 'el', false, hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR)));

        $shares->emailLink($owner, $created['share'], $created['token'], '  Friend@Example.com ', 'el');

        Notification::assertSentOnDemand(MealPlanShareLink::class, function (MealPlanShareLink $notification, array $channels, $notifiable) use ($created): bool {
            $this->assertSame('el', $notification->locale);
            $this->assertSame(['mail'], $channels);
            $this->assertStringEndsWith('#'.$created['token'], $notification->url);

            return $notifiable->routes['mail'] === 'friend@example.com';
        });
        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) use ($created): bool {
            return $message === 'audit.meal_plan_snapshot_emailed'
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), $created['token']);
        })->once();
    }

    public function test_planner_component_previews_creates_emails_and_revokes_a_snapshot_link(): void
    {
        Notification::fake();
        $owner = User::factory()->contributor()->create();
        $plan = MealPlan::factory()->create(['created_by' => $owner->id]);
        $recipe = $this->publicRecipe($owner, 'Planner share stew', 'planner-share-stew');
        app(MealPlanService::class)->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 2);

        $component = Livewire::actingAs($owner)->test(MealPlanner::class, ['locale' => 'el'])
            ->call('previewShareWeek')->assertHasNoErrors()->assertSee('Planner share stew')
            ->call('confirmShareWeek')->assertHasNoErrors();
        $share = MealPlanShare::query()->firstOrFail();
        $url = $component->get('shareUrl');
        $token = $component->get('shareToken');
        $this->assertStringContainsString('?locale=el#'.$token, $url);
        $this->assertSame(hash('sha256', $token), $share->token_hash);

        $component->set('shareEmail', 'friend@example.test')->call('emailWeekShare')->assertHasNoErrors();
        Notification::assertSentOnDemand(MealPlanShareLink::class, fn (MealPlanShareLink $notification, array $channels, $notifiable): bool => $notifiable->routes['mail'] === 'friend@example.test');

        $component->call('revokeWeekShare', $share->id);
        $this->assertNotNull($share->fresh()->revoked_at);
    }

    public function test_fragment_token_redeems_over_authorization_header_and_response_is_not_cacheable_or_indexable(): void
    {
        $owner = User::factory()->contributor()->create();
        $plan = MealPlan::factory()->create(['created_by' => $owner->id]);
        $recipe = $this->publicRecipe($owner, 'Visible roast', 'visible-roast');
        app(MealPlanService::class)->addEntry($owner, $plan, $recipe, $plan->week_start, MealType::Dinner, 4);
        $shares = app(MealPlanShareService::class);
        $preview = $shares->preview($owner, $plan, 'el');
        $created = $shares->create($owner, $plan, 'el', false, hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR)));

        $page = $this->get(route('sharing.week.show', ['locale' => 'el']).'#'.$created['token'])->assertOk()
            ->assertSee('<html lang="el"', false);
        $page->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $page->assertDontSee($created['token'])->assertDontSee('og:title', false);

        $this->getJson(route('sharing.week.content'))->assertNotFound();
        $response = $this->withHeader('Authorization', 'Bearer '.$created['token'])
            ->getJson(route('sharing.week.content'))
            ->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertJsonPath('locale', 'el')
            ->assertJsonPath('page_title', __('sharing.week.title', [], 'el'))
            ->assertJsonPath('heading', __('sharing.week.heading', [], 'el'))
            ->assertJsonPath('snapshot.days.'.$plan->week_start->toDateString().'.0.name', 'Visible roast');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
    }

    public function test_recipe_detail_has_public_share_actions_but_no_protected_share_metadata(): void
    {
        $owner = User::factory()->contributor()->create();
        $public = $this->publicRecipe($owner, 'Open tart', 'open-tart');
        $private = Recipe::factory()->create(['author_id' => $owner->id]);
        $private->fill(['en' => ['title' => 'Private tart', 'slug' => 'private-tart', 'summary' => 'Secret filling']])->save();

        $this->get(route('recipes.show', ['locale' => 'en', 'slug' => 'open-tart']))
            ->assertOk()->assertSee(__('sharing.share_recipe'))
            ->assertSee('data-recipe-share', false)
            ->assertSee('property="og:title" content="Open tart | My Kitchen"', false)
            ->assertSee('data-url="'.route('recipes.show', ['locale' => 'en', 'slug' => 'open-tart']).'"', false);

        $this->actingAs($owner)->get(route('recipes.show', ['locale' => 'en', 'slug' => 'private-tart']))
            ->assertOk()->assertDontSee('data-recipe-share', false)
            ->assertDontSee('og:image', false)->assertSee('noindex, nofollow, noarchive', false)
            ->assertSee('<meta property="og:title" content="Private recipe | My Kitchen">', false)
            ->assertDontSee('<meta property="og:title" content="Private tart', false)
            ->assertDontSee('href="https://fonts.googleapis.com/', false)
            ->assertDontSee('<meta property="og:url" content="'.route('recipes.show', ['locale' => 'en', 'slug' => 'private-tart']).'">', false)
            ->assertSee('content="no-referrer"', false);
    }
}
