<?php

namespace Tests\Feature;

use App\Filament\Pages\Analytics;
use App\Models\Recipe;
use App\Models\User;
use App\Services\AnalyticsReportService;
use App\Services\AnalyticsTracker;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AnalyticsReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['analytics.enabled' => true, 'analytics.share_enabled' => true, 'analytics.product_enabled' => true]);
        $this->withSession(['analytics_consent' => true])->get('/en/analytics-preferences');
        Filament::setCurrentPanel('admin');
    }

    public function test_admin_report_and_export_are_authorized_and_zero_data_is_real(): void
    {
        $admin = User::factory()->admin()->create();
        Livewire::actingAs($admin)->test(Analytics::class)->assertOk()->assertSee('Share actions')->call('range', 7)->assertOk();
        foreach ([User::factory()->editor()->create(), User::factory()->contributor()->create(), User::factory()->create()] as $other) {
            Livewire::actingAs($other)->test(Analytics::class)->assertForbidden();
            $this->actingAs($other)->get('/en/analytics/export?from='.now()->toDateString().'&to='.now()->toDateString())->assertForbidden();
        }
        $this->actingAs($admin)->get('/en/analytics/export?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk();
        Livewire::actingAs($admin)->test(Analytics::class)->set('from', '2020-01-01')->call('applyDates')->assertHasErrors('to');
    }

    public function test_private_subjects_are_removed_from_all_reports_and_csv_and_small_totals_are_suppressed(): void
    {
        $admin = User::factory()->admin()->create();
        $recipe = Recipe::factory()->published()->create();
        $tracker = app(AnalyticsTracker::class);
        $tracker->recipe('recipe_share_copy_success', $recipe, 'copy_link');
        $tracker->operational('recipe_share_internal_created', 'internal');
        $reports = app(AnalyticsReportService::class);
        $day = now('UTC')->toDateString();
        $report = $reports->report($admin, $day, $day);
        $this->assertSame(1, $report['share_actions']);
        $this->assertNull($report['totals']['recipe_share_internal_created']);
        $recipe->forceFill(['visibility' => 'private'])->save();
        $report = $reports->report($admin, $day, $day);
        $this->assertSame([], $report['top']);
        $this->assertSame(0, $report['share_actions']);
        $csv = $this->actingAs($admin)->get('/en/analytics/export?from='.$day.'&to='.$day)->streamedContent();
        $this->assertStringNotContainsString('recipe_share_copy_success', $csv);
        $this->assertStringContainsString('suppressed', $csv);
    }

    public function test_greek_report_labels_and_authoritative_save_count_are_rendered(): void
    {
        $admin = User::factory()->admin()->create();
        $recipe = Recipe::factory()->published()->create();
        $admin->favoriteRecipes()->attach($recipe->id);
        app(AnalyticsTracker::class)->recipe('recipe_share_copy_success', $recipe, 'copy_link');
        $day = now('UTC')->toDateString();
        $report = app(AnalyticsReportService::class)->report($admin, $day, $day);
        $this->assertSame(1, $report['top'][0]['saves']);
        app()->setLocale('el');
        Livewire::actingAs($admin)->test(Analytics::class)->assertOk()->assertSee('Αναλυτικά στοιχεία')->assertSee('Ζώνη ώρας αναφοράς: UTC');
        app()->setLocale('en');
    }

    public function test_reconciliation_is_repeatable_and_preserves_operational_totals(): void
    {
        $tracker = app(AnalyticsTracker::class);
        $tracker->feature('search_performed');
        $tracker->operational('weekly_plan_share_link_created', 'share_link');
        $day = now('UTC')->toDateString();
        foreach ([1, 2] as $iteration) {
            $this->artisan('analytics:reconcile', ['date' => $day])->assertSuccessful();
            $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'search_performed', 'event_count' => 1]);
            $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'weekly_plan_share_link_created', 'event_count' => 1]);
        }
        $this->artisan('analytics:reconcile', ['date' => '2000-01-01'])->assertFailed();
    }

    public function test_retention_preserves_aggregates_and_is_disabled_until_activated(): void
    {
        app(AnalyticsTracker::class)->feature('search_performed');
        DB::table('analytics_events')->update(['occurred_at' => now()->subDays(100)]);
        $this->artisan('analytics:purge')->assertSuccessful();
        $this->assertDatabaseCount('analytics_events', 1);
        config(['analytics.retention_enabled' => true]);
        $this->artisan('analytics:purge')->assertSuccessful();
        $this->assertDatabaseCount('analytics_events', 0);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'search_performed', 'event_count' => 1]);
    }

    public function test_longer_retention_after_purge_cannot_rebuild_missing_raw_history(): void
    {
        $day = now('UTC')->toDateString();
        app(AnalyticsTracker::class)->feature('search_performed');
        $this->travel(100)->days();
        config(['analytics.retention_enabled' => true]);
        $this->artisan('analytics:purge')->assertSuccessful();
        $this->assertDatabaseCount('analytics_events', 0);

        config(['analytics.raw_retention_days' => 365]);
        $this->artisan('analytics:reconcile', ['date' => $day])->assertFailed();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_date' => $day, 'metric_code' => 'search_performed', 'event_count' => 1]);
        $this->travelBack();
    }

    public function test_clock_reversal_does_not_make_purged_raw_history_replayable(): void
    {
        $day = now('UTC')->toDateString();
        app(AnalyticsTracker::class)->feature('search_performed');
        $this->travel(100)->days();
        config(['analytics.retention_enabled' => true]);
        $this->artisan('analytics:purge')->assertSuccessful();
        $this->travelBack();

        $this->artisan('analytics:reconcile', ['date' => $day])->assertFailed();
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_date' => $day, 'metric_code' => 'search_performed', 'event_count' => 1]);
    }
}
