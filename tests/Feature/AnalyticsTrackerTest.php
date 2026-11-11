<?php

namespace Tests\Feature;

use App\Models\Recipe;
use App\Services\AnalyticsTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnalyticsTrackerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['analytics.enabled' => true, 'analytics.share_enabled' => true, 'analytics.product_enabled' => true]);
        $this->withSession(['analytics_consent' => true])->get('/en/analytics-preferences')->assertOk();
    }

    public function test_anonymous_operational_counter_is_atomic_and_replay_safe_without_raw_rows(): void
    {
        $tracker = app(AnalyticsTracker::class);
        $id = (string) Str::uuid();
        $this->assertTrue($tracker->operational('weekly_plan_share_link_created', 'share_link', $id));
        $this->assertFalse($tracker->operational('weekly_plan_share_link_created', 'share_link', $id));
        $this->assertDatabaseCount('analytics_events', 0);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'weekly_plan_share_link_created', 'subject_id' => 0, 'locale' => '', 'event_count' => 1]);
        $this->assertFalse($tracker->operational('forged', 'share_link'));
        $this->assertFalse($tracker->operational('weekly_plan_share_link_created', 'invalid'));
    }

    public function test_public_events_require_consent_and_current_public_visibility(): void
    {
        $recipe = Recipe::factory()->make(['status' => 'published', 'visibility' => 'public', 'published_at' => now()->subDay()]);
        $recipe->fill(['en' => ['title' => 'Soup', 'slug' => 'analytics-soup'], 'el' => ['title' => 'Σούπα', 'slug' => 'analytics-soupa']])->save();
        $tracker = app(AnalyticsTracker::class);
        $id = (string) Str::uuid();
        $this->assertTrue($tracker->recipe('recipe_share_intent', $recipe, 'whatsapp', $id));
        $this->assertFalse($tracker->recipe('recipe_share_intent', $recipe, 'whatsapp', $id));
        $recipe->forceFill(['visibility' => 'private'])->save();
        $this->assertFalse($tracker->recipe('recipe_share_intent', $recipe, 'whatsapp'));
        $this->assertDatabaseCount('analytics_events', 0);
        $this->post('/en/analytics-preferences', ['consent' => 'refuse'])->assertRedirect();
        $this->assertFalse($tracker->feature('search_performed'));
        $this->assertDatabaseCount('analytics_events', 0);
    }

    public function test_flags_bot_exclusion_and_malformed_interactions_fail_closed(): void
    {
        $tracker = app(AnalyticsTracker::class);
        $this->assertFalse($tracker->feature('search_performed', 'malformed'));
        config(['analytics.enabled' => false]);
        $this->assertFalse($tracker->operational('recipe_share_internal_created', 'internal'));
        $this->assertDatabaseCount('analytics_daily_metrics', 0);
        config(['analytics.enabled' => true]);
        $this->withHeader('User-Agent', 'facebookexternalhit')->get('/en/analytics-preferences');
        $this->assertFalse($tracker->feature('search_performed'));
    }

    public function test_failed_analytics_insert_does_not_abort_parent_transaction(): void
    {
        DB::statement('ALTER TABLE analytics_receipts RENAME TO analytics_receipts_unavailable');
        $this->assertFalse(app(AnalyticsTracker::class)->operational('weekly_plan_share_link_created', 'share_link'));
        $this->assertSame(2, DB::selectOne('SELECT 1 + 1 AS answer')->answer);
        DB::statement('ALTER TABLE analytics_receipts_unavailable RENAME TO analytics_receipts');
    }

    public function test_domain_rollback_discards_deferred_analytics(): void
    {
        try {
            DB::transaction(function (): void {
                app(AnalyticsTracker::class)->operational('weekly_plan_share_link_created', 'share_link');
                throw new \RuntimeException('rollback fixture');
            });
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('analytics_daily_metrics', 0);
        }
    }
}
