<?php

namespace Tests\Feature;

use App\Enums\MealType;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\User;
use App\Notifications\MealPlanShareLink;
use App\Services\AnalyticsActionToken;
use App\Services\AnalyticsNotificationListener;
use App\Services\MealPlanService;
use App\Services\MealPlanShareService;
use App\Services\RecipeShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShareAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['analytics.enabled' => true, 'analytics.share_enabled' => true]);
        $this->withSession(['analytics_consent' => true])->get('/en/analytics-preferences');
    }

    private function payload(): array
    {
        $recipe = Recipe::factory()->published()->create();

        return ['token' => app(AnalyticsActionToken::class)->issue($recipe), 'interaction' => (string) Str::uuid(), 'action' => 'copy', 'method' => 'copy_link'];
    }

    public function test_copy_and_external_intents_are_scoped_deduplicated_and_validated(): void
    {
        $payload = $this->payload();
        $this->postJson('/en/analytics/actions', $payload)->assertNoContent();
        $this->postJson('/en/analytics/actions', $payload)->assertNoContent();
        $this->assertDatabaseCount('analytics_events', 1);
        $this->postJson('/en/analytics/actions', [...$payload, 'action' => 'intent', 'method' => 'facebook'])->assertNoContent();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'recipe_share_intent', 'method' => 'facebook', 'event_count' => 1]);
        $this->postJson('/en/analytics/actions', [...$payload, 'action' => 'email_sent'])->assertUnprocessable();
        $this->postJson('/en/analytics/actions', [...$payload, 'token' => 'forged'])->assertNotFound();
        $this->postJson('/en/analytics/actions', [...$payload, 'action' => 'intent', 'method' => 'native'])->assertUnprocessable();
    }

    public function test_native_cancel_is_not_a_completion_and_resolution_requires_started_flow(): void
    {
        $payload = [...$this->payload(), 'method' => 'native'];
        $this->postJson('/en/analytics/actions', [...$payload, 'action' => 'native_resolved'])->assertNoContent();
        $this->assertDatabaseCount('analytics_events', 0);
        foreach (['native_start', 'native_cancelled', 'native_resolved'] as $action) {
            $this->postJson('/en/analytics/actions', [...$payload, 'action' => $action])->assertNoContent();
        }
        $this->assertDatabaseMissing('analytics_events', ['metric_code' => 'recipe_native_share_resolved']);
        $payload['interaction'] = (string) Str::uuid();
        foreach (['native_start', 'native_resolved', 'native_resolved'] as $action) {
            $this->postJson('/en/analytics/actions', [...$payload, 'action' => $action])->assertNoContent();
        }
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'recipe_native_share_resolved', 'event_count' => 1]);
    }

    public function test_withdrawal_visibility_and_bot_requests_prevent_collection(): void
    {
        $payload = $this->payload();
        $this->withHeader('User-Agent', 'Googlebot')->postJson('/en/analytics/actions', $payload)->assertNoContent();
        $this->withHeader('User-Agent', 'Browser')->post('/en/analytics-preferences', ['consent' => 'refuse']);
        $this->postJson('/en/analytics/actions', $payload)->assertNoContent();
        $this->assertDatabaseCount('analytics_events', 0);
        $recipe = Recipe::query()->latest('id')->first();
        $recipe->forceFill(['visibility' => 'private'])->save();
        $this->postJson('/en/analytics/actions', $payload)->assertNotFound();
    }

    public function test_internal_grants_and_revokes_count_only_persisted_transitions(): void
    {
        Notification::fake();
        $owner = User::factory()->contributor()->create();
        $recipient = User::factory()->create();
        $recipe = Recipe::factory()->create(['author_id' => $owner->id, 'visibility' => 'shared']);
        $service = app(RecipeShareService::class);
        $share = $service->share($owner, $recipe, $recipient->email, 'en');
        $service->share($owner, $recipe, $recipient->email, 'en');
        $service->revoke($owner, $share);
        $service->revoke($owner, $share);
        $this->assertDatabaseCount('analytics_events', 0);
        foreach (['recipe_share_internal_created', 'recipe_share_internal_revoked'] as $code) {
            $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => $code, 'event_count' => 1, 'subject_id' => 0, 'locale' => '']);
        }
    }

    public function test_weekly_snapshot_outcomes_are_anonymous_and_opens_are_repeat_filtered(): void
    {
        Notification::fake();
        $owner = User::factory()->contributor()->create();
        $plan = MealPlan::factory()->create(['created_by' => $owner->id]);
        app(MealPlanService::class)->addEntry($owner, $plan, Recipe::factory()->published()->create(), $plan->week_start, MealType::Dinner, 2);
        $service = app(MealPlanShareService::class);
        $preview = $service->preview($owner, $plan, 'en');
        $created = $service->create($owner, $plan, 'en', false, hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR)));
        $service->redeem($created['token']);
        $service->redeem($created['token']);
        $service->emailLink($owner, $created['share'], $created['token'], 'friend@example.test', 'en');
        $service->revoke($owner, $created['share']);
        $service->revoke($owner, $created['share']);
        $this->assertNull($service->redeem($created['token']));
        foreach (['weekly_plan_share_link_created', 'weekly_plan_share_link_opened_authorized', 'weekly_plan_share_email_requested', 'weekly_plan_share_link_revoked'] as $code) {
            $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => $code, 'event_count' => 1, 'subject_id' => 0, 'locale' => '']);
        }
        $this->assertDatabaseMissing('analytics_daily_metrics', ['metric_code' => 'weekly_plan_share_email_sent']);
        $this->assertDatabaseCount('analytics_events', 0);
        $this->assertStringNotContainsString($created['token'], json_encode(DB::table('analytics_daily_metrics')->get()));
    }

    public function test_mail_transport_acceptance_listener_is_retry_safe(): void
    {
        $notification = new MealPlanShareLink('https://example.test/#secret', 'en');
        $listener = app(AnalyticsNotificationListener::class);
        $event = new NotificationSent(new \stdClass, $notification, 'mail', new \stdClass);
        $listener->handle($event);
        $listener->handle($event);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'weekly_plan_share_email_sent', 'event_count' => 1]);
        $this->assertDatabaseCount('analytics_events', 0);
    }
}
