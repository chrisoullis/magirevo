<?php

namespace App\Filament\Pages;

use App\Services\AnalyticsReportService;
use App\Services\AuditLogger;
use App\Support\AnalyticsVocabulary;
use App\Support\AppPermissions;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;

class Analytics extends Page
{
    protected string $view = 'filament.pages.analytics';

    #[Locked]
    public string $reportFrom = '';

    #[Locked]
    public string $reportTo = '';

    public string $trendMetric = 'recipe_view';

    public string $from = '';

    public string $to = '';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdministrator() === true && auth()->user()->can(AppPermissions::ANALYTICS_VIEW);
    }

    public static function getNavigationLabel(): string
    {
        return __('analytics.title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('analytics.title');
    }

    public function mount(): void
    {
        $this->from = now('UTC')->subDays(29)->toDateString();
        $this->to = now('UTC')->toDateString();
        $this->reportFrom = $this->from;
        $this->reportTo = $this->to;
        app(AuditLogger::class)->record('analytics_report_accessed');
    }

    public function range(int $days): void
    {
        abort_unless(self::canAccess(), 403);
        abort_unless(in_array($days, [7, 30, 90], true), 422);
        $this->from = now('UTC')->subDays($days - 1)->toDateString();
        $this->to = now('UTC')->toDateString();
        $this->reportFrom = $this->from;
        $this->reportTo = $this->to;
    }

    public function applyDates(): void
    {
        app(AnalyticsReportService::class)->authorize(auth()->user());
        app(AnalyticsReportService::class)->dates($this->from, $this->to);
        $this->reportFrom = $this->from;
        $this->reportTo = $this->to;
    }

    protected function getViewData(): array
    {
        $report = app(AnalyticsReportService::class)->report(auth()->user(), $this->reportFrom, $this->reportTo);
        $metric = in_array($this->trendMetric, [...AnalyticsVocabulary::SHARES, ...AnalyticsVocabulary::PRODUCT], true) ? $this->trendMetric : 'recipe_view';
        $featureTrend = [];
        $metricRows = collect($report['rows'])->where('code', $metric)->groupBy('date');
        foreach ($report['trend'] as $date => $ignored) {
            $bucket = $metricRows->get($date, collect());
            $featureTrend[$date] = $bucket->contains(fn ($row) => $row['count'] === null) ? null : (int) $bucket->sum('count');
        }

        return ['report' => $report, 'featureTrend' => $featureTrend];
    }
}
