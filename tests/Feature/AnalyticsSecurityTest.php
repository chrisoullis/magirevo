<?php

namespace Tests\Feature;

use App\Filament\Pages\Analytics;
use App\Models\Recipe;
use App\Models\User;
use App\Services\AnalyticsActionToken;
use App\Services\AnalyticsReportService;
use App\Services\AnalyticsTracker;
use App\Support\AppPermissions;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AnalyticsSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['analytics.enabled' => true, 'analytics.share_enabled' => true, 'analytics.product_enabled' => true]);
        $this->withSession(['analytics_consent' => true])->get('/en/analytics-preferences');
        Filament::setCurrentPanel('admin');
    }

    public function test_dedicated_permission_removal_denies_page_hydration_and_export(): void
    {
        $admin = User::factory()->admin()->create();
        $page = Livewire::actingAs($admin)->test(Analytics::class)->assertOk();
        $role = $admin->roles()->first();
        $role->revokePermissionTo([AppPermissions::ANALYTICS_VIEW, AppPermissions::ANALYTICS_EXPORT]);
        $admin->unsetRelation('roles')->unsetRelation('permissions');
        $page->call('range', 7)->assertForbidden();
        $this->actingAs($admin)->get('/en/analytics/export?from='.now()->toDateString().'&to='.now()->toDateString())->assertForbidden();
    }

    public function test_daily_suppression_cannot_be_bypassed_by_range_rollups_or_lower_configuration(): void
    {
        $admin = User::factory()->admin()->create();
        $tracker = app(AnalyticsTracker::class);
        $now = now('UTC');
        for ($i = 0; $i < 19; $i++) {
            $tracker->feature('search_performed');
        }
        $this->travel(1)->days();
        $tracker->feature('search_performed');
        config(['analytics.suppression_threshold' => 1]);
        $report = app(AnalyticsReportService::class)->report($admin, $now->toDateString(), now('UTC')->toDateString());
        $this->assertNull($report['totals']['search_performed']);
        $this->assertNull($report['search_zero_rate']);
        $this->travelBack();
    }

    public function test_utc_boundary_reconciliation_and_content_erasure_preserve_privacy(): void
    {
        config(['app.timezone' => 'Asia/Nicosia']);
        $recipe = Recipe::factory()->published()->create();
        $clock = CarbonImmutable::now('UTC')->startOfDay()->addDay()->subSecond();
        $this->travelTo($clock);
        $tracker = app(AnalyticsTracker::class);
        $tracker->recipe('recipe_share_copy_success', $recipe, 'copy_link');
        $this->travelTo($clock->addSeconds(2));
        $tracker->recipe('recipe_share_copy_success', $recipe, 'copy_link');
        $this->assertSame(2, DB::table('analytics_daily_metrics')->where('metric_code', 'recipe_share_copy_success')->distinct()->count('metric_date'));
        $this->artisan('analytics:reconcile', ['date' => $clock->toDateString()])->assertSuccessful();
        $this->assertSame(2, (int) DB::table('analytics_daily_metrics')->sum('event_count'));
        $recipe->forceFill(['visibility' => 'private'])->save();
        $this->assertDatabaseCount('analytics_events', 0);
        $this->assertDatabaseCount('analytics_daily_metrics', 0);
        $this->travelBack();
    }

    public function test_public_ingestion_is_rate_limited_and_expired_tokens_fail_closed(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $payload = ['token' => app(AnalyticsActionToken::class)->issue($recipe), 'interaction' => (string) Str::uuid(), 'action' => 'copy', 'method' => 'copy_link'];
        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/en/analytics/actions', $payload)->assertNoContent();
        }
        $this->postJson('/en/analytics/actions', $payload)->assertTooManyRequests();
        $this->assertDatabaseCount('analytics_events', 1);
        $this->travel(3)->hours();
        $this->postJson('/en/analytics/actions', $payload)->assertNotFound();
        $this->travelBack();
    }

    public function test_native_terminal_outcome_cannot_be_reopened_by_replaying_start(): void
    {
        $recipe = Recipe::factory()->published()->create();
        $payload = ['token' => app(AnalyticsActionToken::class)->issue($recipe), 'interaction' => (string) Str::uuid(), 'method' => 'native'];
        foreach (['native_start', 'native_cancelled', 'native_start', 'native_resolved'] as $action) {
            $this->postJson('/en/analytics/actions', [...$payload, 'action' => $action])->assertNoContent();
        }
        $this->assertDatabaseMissing('analytics_events', ['metric_code' => 'recipe_native_share_resolved']);
    }
}
